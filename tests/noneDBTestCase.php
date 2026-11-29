<?php

namespace noneDB\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Base test case class for noneDB tests
 *
 * Provides common setup, teardown, and utility methods for all tests.
 */
abstract class noneDBTestCase extends TestCase
{
    use \noneDB\Tests\Support\Platform;

    /**
     * @var \noneDB
     */
    protected $noneDB;

    /**
     * @var string Test database directory
     */
    protected $testDbDir;

    /**
     * @var string Test database name
     */
    protected $testDbName = 'phpunit-test-db';

    /** NONEDB_CACHE_CHECK: databases of more data bytes are not checked (a check holds a model of every record) */
    public const CACHE_CHECK_LIMIT = 65536;
    /** The file that discards what is written to it, for the output of a child process nobody reads */
    public const NULL_DEVICE = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

    /** @var string|null NONEDB_CACHE_CHECK: the file the test's child processes write their findings to */
    private $cacheCheckSink = null;

    /** @var string|null why the test is not checked (withoutCacheCheck()) */
    private $cacheCheckOff = null;

    /**
     * Set up test environment before each test
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->testDbDir = TEST_DB_DIR;

        // Clean test directory before each test
        $this->cleanTestDirectory();

        // Clear config cache to ensure fresh config loading
        \noneDB::clearConfigCache();

        // Create fresh noneDB instance with test config
        $this->noneDB = new \noneDB([
            'secretKey' => 'test_secret_key_for_unit_tests',
            'dbDir' => $this->testDbDir,
            'autoCreateDB' => true,
            'shardingEnabled' => true,
            'shardSize' => 10000
        ]);

        // getDatabaseContents() flushes the write buffer for consistency

        // NONEDB_CACHE_CHECK=1: every lock session of the test, and of the child processes it starts through
        // childScript(), is checked by tests/Support/CacheCoherence.php; a finding fails the test in tearDown().
        // NONEDB_CACHE_CHECK_REPORT=FILE: one JSON line per test (findings, sessions checked, why a test is left out)
        $this->cacheCheckOff = null;
        if (getenv('NONEDB_CACHE_CHECK')) {
            $this->cacheCheckSink = sys_get_temp_dir() . '/nonedb_cache_check_' . getmypid() . '.log';
            @unlink($this->cacheCheckSink);
            putenv('NONEDB_CACHE_CHECK_SINK=' . $this->cacheCheckSink);
            \noneDB\Tests\Support\CacheCoherence::take();
            \noneDB\Tests\Support\CacheCoherence::counts();
            \noneDB\Tests\Support\CacheCoherence::enable(self::CACHE_CHECK_LIMIT);
        }
    }

    /**
     * Leave this test out of the NONEDB_CACHE_CHECK run: for a test that puts a wrong derived file or cache entry
     * in place on purpose, or that runs the check itself. The reason goes to the report.
     */
    protected function withoutCacheCheck(string $reason): void
    {
        $this->cacheCheckOff = $reason;
        if ($this->cacheCheckSink !== null) {
            \noneDB\Tests\Support\CacheCoherence::disable();
            putenv('NONEDB_CACHE_CHECK_SINK');
        }
    }

    /**
     * Clean up after each test
     */
    protected function tearDown(): void
    {
        // PHPUnit keeps every test object until the end of the run: drop the instance (and its engine)
        $this->noneDB = null;
        // Process-wide test hooks never outlive the test that set them
        foreach (['syncFn', 'flushFn', 'writeFn', 'renameFn', 'sleepFn', 'osFamily', 'sessionHook', 'sortRunBytes'] as $hook) {
            \noneDB\Tests\Support\Testing::set($hook, null);
        }
        // Clean test directory after each test
        $this->cleanTestDirectory();

        if ($this->cacheCheckSink !== null) {
            $findings = [];
            if ($this->cacheCheckOff === null) {
                \noneDB\Tests\Support\CacheCoherence::disable();
                $findings = \noneDB\Tests\Support\CacheCoherence::take();
                foreach (is_file($this->cacheCheckSink) ? file($this->cacheCheckSink, FILE_IGNORE_NEW_LINES) : [] as $line) {
                    $findings[] = 'a child process: ' . json_decode($line);
                }
            }
            [$checked, $skipped] = \noneDB\Tests\Support\CacheCoherence::counts();
            @unlink($this->cacheCheckSink);
            putenv('NONEDB_CACHE_CHECK_SINK');
            $this->cacheCheckSink = null;
            $report = getenv('NONEDB_CACHE_CHECK_REPORT');
            if (is_string($report) && $report !== '') {
                file_put_contents($report, json_encode(['test' => static::class . '::' . $this->getName(), 'findings' => $findings,
                    'checked' => $checked, 'skipped' => $skipped, 'off' => $this->cacheCheckOff]) . "\n", FILE_APPEND | LOCK_EX);
            }
            if ($findings !== []) {
                $this->fail("the cache coherence check found:\n  " . implode("\n  ", $findings));
            }
        }

        parent::tearDown();
        // PHPUnit keeps every test object until the end of the run, and the engine counts the runner's memory (the
        // automatic cache limit is half of memory_limit): what a test class keeps in its properties goes with its
        // test, and so do the cycles its closures and instances leave behind
        $own = array_diff_key((fn () => get_object_vars($this))->call($this), get_class_vars(TestCase::class));
        $names = array_keys($own);
        $own = null;
        (function () use ($names): void {
            foreach ($names as $name) {
                unset($this->$name);
            }
        })->call($this);
        gc_collect_cycles();
    }

    /** For a test of durable mode under another platform's name: no directory can be synced on Windows */
    protected function needsDirectorySyncs(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('durable mode needs directory syncs');
        }
    }

    /**
     * Remove all files from test database directory
     */
    protected function cleanTestDirectory(): void
    {
        // Clear PHP's file stat cache
        clearstatcache(true);

        // Clear noneDB's static cache to prevent cross-test pollution
        \noneDB::clearStaticCache();

        // Clear config cache for fresh config on each test
        \noneDB::clearConfigCache();

        if (!file_exists($this->testDbDir)) {
            mkdir($this->testDbDir, 0777, true);
            return;
        }

        // Everything in the directory goes: store files, database directories, maintenance leftovers
        foreach (scandir($this->testDbDir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeDirectoryTree(rtrim($this->testDbDir, '/') . '/' . $entry);
            }
        }

        // Clear stat cache again after cleanup
        clearstatcache(true);
    }

    /**
     * Remove a file or a directory with everything in it (no error when it doesn't exist).
     * Close noneDB's kept lock handles first (\noneDB::clearStaticCache()) when the tree holds a store.
     */
    protected function removeDirectoryTree(string $path): void
    {
        $path = rtrim($path, '/');
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->removeDirectoryTree($path . '/' . $entry);
                }
            }
            @chmod($path, 0777);
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
        clearstatcache(true, $path);
    }

    /**
     * Locator of a database: the name of its directory {locator}.ndb4 in dbDir (docs/STORAGE_FORMAT.md §1),
     * computed independently of noneDB; $key defaults to the key the test instances use
     */
    protected function locatorOf(string $dbName, string $key = 'test_secret_key_for_unit_tests'): string
    {
        return \noneDB\Tests\Support\Formats::locatorOf(...func_get_args());
    }

    /**
     * keyCheck of a key: how STORE lists it (docs/STORAGE_FORMAT.md §1), computed independently of noneDB
     */
    protected function keyCheckOf(string $key = 'test_secret_key_for_unit_tests'): string
    {
        return \noneDB\Tests\Support\Formats::keyCheckOf(...func_get_args());
    }

    /**
     * Encode a metadata record (STORE, FORMAT, CURRENT, metadata, ...) as docs/STORAGE_FORMAT.md §2 specifies:
     * one line of JSON (unescaped slashes and Unicode, zero fractions kept, serialize_precision -1), members in
     * the given order, "checksum" last = SHA-256 of the encoding without it followed by "\n".
     * An array formatOptions member that is empty is written as {} (§4.1); other members that must be
     * objects are passed as objects (decode with json_decode($raw) to keep them).
     *
     * @param array|object $record
     */
    /**
     * A sealed record of STORAGE_FORMAT.md §2 read as the format says: the checksum over the bytes before
     * ',"checksum"' plus "}\n", magic and kind; null when it doesn't verify
     */
    protected function openSealedRecord(string $raw, string $kind): ?array
    {
        return \noneDB\Tests\Support\Formats::openSealedRecord(...func_get_args());
    }

    protected function sealRecord($record): string
    {
        return \noneDB\Tests\Support\Formats::sealRecord(...func_get_args());
    }

    /**
     * An internal method of the engine, called through noneDB\Tests\Support\Testing:
     * ->invoke($db, ...$args) calls it for that instance
     */
    protected function getPrivateMethod(string $methodName): InternalMethod
    {
        return new InternalMethod($methodName);
    }

    /**
     * A value of $this->noneDB's engine (a setting or a cache)
     * @return mixed
     */
    protected function getPrivateProperty(string $propertyName)
    {
        return \noneDB\Tests\Support\Testing::getOf($this->noneDB, $propertyName);
    }

    /**
     * Set a value of $this->noneDB's engine (a setting or a cache)
     */
    protected function setPrivateProperty(string $propertyName, $value): void
    {
        \noneDB\Tests\Support\Testing::setOf($this->noneDB, $propertyName, $value);
    }

    /**
     * Insert sample data for testing
     *
     * @param string $dbName Database name
     * @param int $count Number of records to insert
     * @return array The inserted data
     */
    protected function insertSampleData(string $dbName, int $count = 3): array
    {
        $data = [];
        for ($i = 1; $i <= $count; $i++) {
            $data[] = [
                'username' => 'user' . $i,
                'email' => 'user' . $i . '@example.com',
                'age' => 20 + $i,
                'active' => ($i % 2 === 0)
            ];
        }

        $this->noneDB->insert($dbName, $data);

        return $data;
    }

    /**
     * Main data file of a (single-layout) database
     *
     * @param string $dbName Database name
     * @return string Full path to its data file
     */
    protected function getDbFilePath(string $dbName): string
    {
        return $this->dbPath($dbName, 'data');
    }

    /**
     * Path of a file of a database in the storage layout (docs/STORAGE_FORMAT.md), by its role:
     *   home, lock, format, current, gen                 the directory, LOCK, FORMAT, CURRENT, active generation
     *   data / kix [shard]                                segments/{main|sN}.jsonl / .kix
     *   shards, indexes                                   shards.json, indexes.json
     *   buffer, flushing <firstKey>                       buffer/pending.jsonl, buffer/flushing.{K}.jsonl
     *   fx / rx <field> [shard], gfx / grx <field>        secondary indexes
     *   recovery, recovery1, quarantine                   recovery/log.jsonl, log.1.jsonl, recovery/
     * The active generation is read from CURRENT (generation 1 when there is none).
     */
    protected function dbPath(string $dbName, string $role = 'data', ...$args): string
    {
        $home = rtrim($this->testDbDir, '/') . '/' . $this->locatorOf($dbName) . '.ndb4/';
        $current = @file_get_contents($home . 'CURRENT');
        $record = $current === false ? null : json_decode($current, true);
        $gen = $home . 'generations/' . (is_array($record) && is_int($record['generation'] ?? null) ? $record['generation'] : 1) . '/';
        $seg = function ($shard) {
            return $shard === null ? 'main' : 's' . (int)$shard;
        };
        $token = function ($field) {
            return \noneDB\Tests\Support\Formats::indexToken((string)$field);
        };
        switch ($role) {
            case 'home': return $home;
            case 'lock': return $home . 'LOCK';
            case 'format': return $home . 'FORMAT';
            case 'current': return $home . 'CURRENT';
            case 'gen': return $gen;
            case 'data': return $gen . 'segments/' . $seg($args[0] ?? null) . '.jsonl';
            case 'kix': return $gen . 'segments/' . $seg($args[0] ?? null) . '.kix';
            case 'shards': return $gen . 'shards.json';
            case 'indexes': return $gen . 'indexes.json';
            case 'buffer': return $gen . 'buffer/pending.jsonl';
            case 'flushing': return $gen . 'buffer/flushing.' . (int)$args[0] . '.jsonl';
            case 'fx': return $gen . 'indexes/' . $seg($args[1] ?? null) . '.' . $token($args[0]) . '.fx';
            case 'gfx': return $gen . 'indexes/' . $token($args[0]) . '.gfx';
            case 'rx': return $gen . 'spatial/' . $seg($args[1] ?? null) . '.' . $token($args[0]) . '.rx';
            case 'grx': return $gen . 'spatial/' . $token($args[0]) . '.grx';
            case 'recovery': return $home . 'recovery/log.jsonl';
            case 'recovery1': return $home . 'recovery/log.1.jsonl';
            case 'quarantine': return $home . 'recovery/';
        }
        throw new \InvalidArgumentException("unknown database file role $role");
    }

    /**
     * Every file of a database (recursively), relative to its directory, sorted
     * @return string[]
     */
    protected function dbFiles(string $dbName): array
    {
        $home = $this->dbPath($dbName, 'home');
        $files = [];
        $walk = function (string $dir) use (&$walk, &$files, $home): void {
            foreach (@scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (is_dir($dir . $entry)) {
                    $walk($dir . $entry . '/');
                } else {
                    $files[] = substr($dir . $entry, strlen($home));
                }
            }
        };
        $walk($home);
        sort($files);
        return $files;
    }

    /**
     * Assert that database file exists
     *
     * @param string $dbName Database name
     */
    protected function assertDatabaseExists(string $dbName): void
    {
        $filePath = $this->getDbFilePath($dbName);
        $this->assertFileExists($filePath, "Database file should exist: {$dbName}");
    }

    /**
     * Assert that database file does not exist
     *
     * @param string $dbName Database name
     */
    protected function assertDatabaseNotExists(string $dbName): void
    {
        $filePath = $this->getDbFilePath($dbName);
        $this->assertFileDoesNotExist($filePath, "Database file should not exist: {$dbName}");
    }

    /**
     * Get database contents directly from file
     * Flushes any buffered data first to ensure consistency
     * Computed from the data file alone, like an index rebuilt from it: the last line of a key wins,
     * a tombstone {"__nonedb_deleted":key} deletes (the .kix file is a checkpoint that may lag behind)
     *
     * @param string $dbName Database name
     * @return array|null Returns normalized format: ['data' => [...records...]]
     */
    protected function getDatabaseContents(string $dbName): ?array
    {
        // Flush buffer first to ensure all data is written to file
        $this->noneDB->flush($dbName);

        $filePath = $this->getDbFilePath($dbName);

        if (!file_exists($filePath)) {
            return null;
        }

        $records = [];
        foreach (explode("\n", (string)file_get_contents($filePath)) as $line) {
            $record = json_decode($line, true);
            if (!is_array($record)) {
                continue;
            }
            if (count($record) === 1 && isset($record['__nonedb_deleted'])) {
                unset($records[$record['__nonedb_deleted']]);
            } elseif (isset($record['key'])) {
                $key = $record['key'];
                unset($record['key']);
                $records[$key] = $record;
            }
        }

        // Sort by key to maintain order
        ksort($records);
        return ['data' => array_values($records)];
    }

    // ------------------------------------------------------------------
    // Key-index checkpoints (docs/STORAGE_FORMAT.md §6.4), read and written here independently of the
    // engine: tests check the files against the documented format, and craft files to set up states
    // ------------------------------------------------------------------

    /**
     * Decode a .kix file: ['header' => array, 'entries' => [key => [offset, length]]] (live keys, ascending).
     * Throws when the file breaks the documented format (header, block size, block crc, body length).
     */
    /** A derived file's header with its crc as the last member (STORAGE_FORMAT.md §6.5) */
    protected function sealHeaderLine(string $json): string
    {
        return \noneDB\Tests\Support\Formats::sealHeaderLine(...func_get_args());
    }

    /** [header, nodes] of an .rx file (STORAGE_FORMAT.md §6.5): id => [level, box, items], a leaf's items as entries of five integers */
    protected function readRTreeFile(string $path): array
    {
        return \noneDB\Tests\Support\Formats::readRTreeFile(...func_get_args());
    }

    /** Write an .rx file (STORAGE_FORMAT.md §6.5) of readRTreeFile()'s header and nodes, with the crcs that fit */
    protected function writeRTreeFile(string $path, array $header, array $nodes): void
    {
        \noneDB\Tests\Support\Formats::writeRTreeFile(...func_get_args());
    }

    /** The members of a derived file's header; throws when its crc doesn't fit (§6.5) */
    protected function openHeaderLine(string $path, string $line): ?array
    {
        return \noneDB\Tests\Support\Formats::openHeaderLine(...func_get_args());
    }

    protected function readKeyIndexFile(string $path): array
    {
        return \noneDB\Tests\Support\Formats::readKeyIndexFile(...func_get_args());
    }

    /**
     * Write a .kix file as the documented format describes it ($header: every member but layout, base and
     * slots, which follow from $entries and $base; layout chosen by the documented rule unless given)
     */
    protected function writeKeyIndexFile(string $path, array $header, array $entries, int $base = 0, ?string $layout = null): void
    {
        \noneDB\Tests\Support\Formats::writeKeyIndexFile(...func_get_args());
    }

    // ------------------------------------------------------------------
    // Paged field indexes .fx (docs/STORAGE_FORMAT.md §6.5.1), read and written independently
    // ------------------------------------------------------------------

    /**
     * Decode an .fx file: [header, map]. The map has the shape of the values: bucket id => key when there is
     * one, => [keys] (ascending) when there are several. Throws when the file breaks the documented format:
     * header, page crc, directory order and coverage, entry encoding.
     */
    /** STORAGE_FORMAT.md §6.5: the `v` of an .fx/.gfx file: 1 for a field name without ".", 2 with "." (a path) */
    protected static function fieldIndexVersion(string $field): int
    {
        return \noneDB\Tests\Support\Formats::fieldIndexVersion(...func_get_args());
    }

    protected function readFieldIndexFile(string $path): array
    {
        return \noneDB\Tests\Support\Formats::readFieldIndexFile(...func_get_args());
    }

    /**
     * Write an .fx file as §6.5.1 describes it ($header: kind, field, s, e, h, ...; pg is computed; $map in the shape
     * readFieldIndexFile() returns)
     */
    protected function writeFieldIndexFile(string $path, array $header, array $map): void
    {
        \noneDB\Tests\Support\Formats::writeFieldIndexFile(...func_get_args());
    }

    // ------------------------------------------------------------------
    // Global field index .gfx (docs/STORAGE_FORMAT.md §6.5.2), read and written independently
    // ------------------------------------------------------------------

    /** The bucket id of an indexable value (§6.5.1): its type letter, then its value */
    protected function bucketIdOf($value): string
    {
        return \noneDB\Tests\Support\Formats::bucketIdOf(...func_get_args());
    }

    /** The six probe rows of a bucket id in filters of $bits bits */
    protected function filterProbes(string $id, int $bits): array
    {
        return \noneDB\Tests\Support\Formats::filterProbes(...func_get_args());
    }

    /** The filter of a shard holding these values: $bits bits (bit r: byte ⌊r / 8⌋, value 1 << (r mod 8)) */
    protected function shardFilter(array $values, int $bits): string
    {
        return \noneDB\Tests\Support\Formats::shardFilter(...func_get_args());
    }

    /** The filter of a shard whose field index holds these bucket ids */
    protected function shardFilterOfIds(array $ids, int $bits): string
    {
        return \noneDB\Tests\Support\Formats::shardFilterOfIds(...func_get_args());
    }

    /** True when a filter may hold the value (its six probe bits are set) */
    protected function filterMayHold(string $filter, $value): bool
    {
        return \noneDB\Tests\Support\Formats::filterMayHold(...func_get_args());
    }

    /** Rows per page of a .gfx (§6.5.2): P = min(M, max(1, 4096 / (W / 8))) */
    protected function globalPageRows(int $bits, int $width): int
    {
        return \noneDB\Tests\Support\Formats::globalPageRows(...func_get_args());
    }

    /** Where shard $shard's bit of row $row is in a .gfx file: [byte offset in the file, bit value] */
    protected function globalBitAt(string $path, array $header, int $row, int $shard): array
    {
        return \noneDB\Tests\Support\Formats::globalBitAt(...func_get_args());
    }

    /**
     * Decode a .gfx file: [header, filters] (shard id => its filter, $bits bits, for every shard of sh). Throws when
     * the file breaks §6.5.2: header members and their order, sizes, shard ids, body length, page crcs.
     */
    protected function readGlobalFieldFile(string $path): array
    {
        return \noneDB\Tests\Support\Formats::readGlobalFieldFile(...func_get_args());
    }

    /**
     * Write a .gfx file as §6.5.2 describes it ($header: field, le, bits, width, sh; $filters: shard => its filter;
     * every other bit zero)
     */
    protected function writeGlobalFieldFile(string $path, array $header, array $filters): void
    {
        \noneDB\Tests\Support\Formats::writeGlobalFieldFile(...func_get_args());
    }

    /**
     * The key index a data file implies (independent model): live key => [offset, length] of its last line
     */
    protected function keyIndexOfData(string $dataFile): array
    {
        return \noneDB\Tests\Support\Formats::keyIndexOfData(...func_get_args());
    }

    /**
     * Create a new noneDB instance configured for test directory
     *
     * @return \noneDB
     */
    protected function createTestInstance(): \noneDB
    {
        return new \noneDB([
            'secretKey' => 'test_secret_key_for_unit_tests',
            'dbDir' => $this->testDbDir,
            'autoCreateDB' => true,
            'shardingEnabled' => true,
            'shardSize' => 10000
        ]);
    }
}
