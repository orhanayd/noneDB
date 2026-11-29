<?php

// The registry of the engine's caches (docs/ARCHITECTURE.md "Caches"): every cache of the Runtime and the Kernel,
// what its entries are keyed by, and what each function that drops caches does with it. In tests only: the engine
// (noneDB.php) never contains it, its drop functions are written out (tests/Integration/CacheRegistryTest.php holds
// them to this table)

namespace noneDB\Tests\Support;

/**
 * A cache is a value the engine derived (from a file, a name, a setting) and believes later without deriving it
 * again, or what it notes of such a value (that a key index covers its data file, when an entry was used last, what
 * waits for the next session of a database). Everything else the Runtime and the Kernel hold is in NOT_CACHES, with
 * what it is: a setting, a counter, a hook of the test build, the state of what is running, a report.
 *
 * CACHES: name => [
 *   'owner' => 'runtime' (process-wide), 'linked' (process-wide, and every instance's view `view` is linked to it while
 *              the static cache is on: Kernel::linkCaches()), 'kernel' (one instance's alone),
 *   'view'  => the Kernel property of a linked cache,
 *   'by'    => what its keys are: 'segment' (a path of one segment's files: data, .kix, .fx, .rx, with what an entry
 *              adds after "#"), 'generation' (a path of a generation that is no segment's: the directory itself,
 *              shards.json, rules, indexes.json, a global index, a buffer, the shard prefix), 'lock' (the database's
 *              LOCK file), 'name' (the database name), 'process' (nothing of a database: a field, dbDir, a setting),
 *              'handles' (open files, by the LOCK file they are of),
 *   'keys'  => the keys a test plants ({home} the database directory, {lock} its LOCK file, {gen} its active
 *              generation, {old} another generation, {seg} main, s1, s2, s11, {name} its name, {fp} the instance's
 *              key fingerprint); none: the test leaves the values the engine put there (they are read by the
 *              functions themselves) or compares the whole value,
 *   'drops' => function => what it does with the entries: 'keep' (all stay), 'all' (all go), 'database' (those of
 *              the database it names go, the others' stay), 'written' (invalidateWrittenSegments() with segment s1
 *              written: of the database it names the entries of s1's files and every entry that is no file of one
 *              segment of the active generation go, those of the other segments stay), 'shard' (forgetShards() of
 *              shard 1: the entries of shard 1's files of the active generation go), 'unkinded' (of the database it
 *              names the entries without a 'kind' go: what describes data bytes has one and stays), 'idle'
 *              (forgetIdleDatabases(): the entries of a database the process holds no index of and no LOCK handle
 *              of go), 'inner-written' / 'inner-shard' (the entry stays, what it lists of the written segment / of the
 *              removed shard goes), 'renewed' (the entry of the database it names is replaced: bumpEpoch() writes the
 *              state record of the new epoch, and the process takes its caches to be checked against it),
 * ]
 *
 * The functions: invalidateDbCaches() (a new epoch: a file of the database may have been replaced),
 * refreshDbCaches() (another process wrote within the epoch: the files only grew), invalidateWrittenSegments() (the
 * undo of a write), forgetShards() (a compaction removed shards), Layout::forgetDatabaseLayout() (the layout may have
 * changed), LockManager::bumpEpoch() (this process takes a new epoch before it replaces a data file), evictCaches()
 * (the process is over its cache limit; here a limit that drops everything it may drop), forgetIdleDatabases() (a
 * process over its limit forgets the databases it holds nothing of), clearStaticCache().
 *
 * Every cache has a rule of the cache coherence check (tests/Support/CacheCoherence.php) or the reason it has none
 * there (CacheCoherence::NO_RULE).
 */
final class CacheRegistry
{
    public const FUNCTIONS = [
        'invalidateDbCaches', 'refreshDbCaches', 'invalidateWrittenSegments', 'forgetShards', 'forgetDatabaseLayout',
        'bumpEpoch', 'evictCaches', 'forgetIdleDatabases', 'clearStaticCache',
    ];

    /** The functions that work on the caches of the instance they are called on (its own maps, or the linked ones) */
    public const PER_INSTANCE = ['invalidateDbCaches', 'refreshDbCaches', 'invalidateWrittenSegments', 'forgetShards', 'forgetDatabaseLayout', 'bumpEpoch'];

    private const SEGMENT = ['segment'];

    public const CACHES = [
        // -- The indexes: the entries the cache limit drops one by one, least recently used first
        'staticIndexCache' => ['owner' => 'linked', 'view' => 'indexCache', 'by' => self::SEGMENT,
            'keys' => ['{gen}segments/{seg}.kix', '{old}segments/{seg}.kix'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'shard', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'all',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        'staticFieldIndexCache' => ['owner' => 'linked', 'view' => 'fieldIndexCache', 'by' => ['segment', 'generation'],
            // a field index (kind fx), its pages, the bytes held of a data file (kind data), the index list, a global
            // field index and its exact map
            'keys' => ['{gen}indexes/{seg}.tok.fx', '{gen}indexes/{seg}.tok.fx#pg', '{gen}segments/{seg}.jsonl', '{old}indexes/{seg}.tok.fx',
                '{gen}indexes.json', '{gen}indexes/tok.gfx', '{gen}indexes/tok.gfx#hot'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'unkinded', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'shard', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'all',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        'staticSpatialIndexCache' => ['owner' => 'linked', 'view' => 'spatialIndexCache', 'by' => self::SEGMENT,
            'keys' => ['{gen}spatial/{seg}.loc.rx', '{old}spatial/{seg}.loc.rx'],
            // (forgetShards(): the removal of a shard's files drops their R-trees, ShardRouter::setOrphanShardsAside())
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'unkinded', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'all',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        'staticGlobalSpatialIndexCache' => ['owner' => 'linked', 'view' => 'globalSpatialIndexCache', 'by' => ['generation'],
            'keys' => ['{gen}spatial/loc.grx'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'all',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        'tailCache' => ['owner' => 'runtime', 'by' => self::SEGMENT,
            'keys' => ['{gen}segments/{seg}.jsonl'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'database', 'evictCaches' => 'all',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        // -- What is noted of an index entry, under its key
        'staticVerifiedIndexes' => ['owner' => 'linked', 'view' => 'verifiedIndexes', 'by' => self::SEGMENT,
            'keys' => ['{gen}segments/{seg}.kix'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'shard', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'all',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'staticWritableIndexes' => ['owner' => 'linked', 'view' => 'writableIndexes', 'by' => self::SEGMENT,
            'keys' => ['{gen}segments/{seg}.kix'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'shard', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'all',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'cacheTouch' => ['owner' => 'runtime', 'by' => ['segment', 'generation'],
            'keys' => ['{gen}segments/{seg}.kix', '{gen}indexes/{seg}.tok.fx', '{gen}indexes/{seg}.tok.fx#pg', '{gen}segments/{seg}.jsonl',
                '{gen}spatial/{seg}.loc.rx', '{gen}indexes.json', '{gen}indexes/tok.gfx', '{gen}indexes/tok.gfx#hot', '{gen}spatial/loc.grx'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'shard', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'all',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        // -- What a process knows of the files of a database
        'staticMetaCache' => ['owner' => 'linked', 'view' => 'metaCache', 'by' => ['generation'],
            'keys' => ['{gen}shards.json', '{gen}rules'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'staticGenerationFiles' => ['owner' => 'linked', 'view' => 'generationFiles', 'by' => ['generation'],
            'keys' => ['{gen}', '{old}'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'staticShardFilesUpTo' => ['owner' => 'linked', 'view' => 'shardFilesUpTo', 'by' => ['generation'],
            'keys' => ['{gen}segments/s'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'staticDataSizes' => ['owner' => 'linked', 'view' => 'dataSizes', 'by' => self::SEGMENT,
            'keys' => ['{gen}segments/{seg}.jsonl'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'staticDataEpochs' => ['owner' => 'linked', 'view' => 'dataEpochs', 'by' => self::SEGMENT,
            'keys' => ['{gen}segments/{seg}.jsonl'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'database', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'secondaryChecked' => ['owner' => 'runtime', 'by' => self::SEGMENT,
            'keys' => ['{gen}segments/{seg}.jsonl'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'database', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'bufferCounts' => ['owner' => 'runtime', 'by' => ['generation'],
            'keys' => ['{gen}buffer/pending.jsonl'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'bufferEnds' => ['owner' => 'runtime', 'by' => ['generation'],
            'keys' => ['{gen}buffer/pending.jsonl'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        // -- ... and of the database, by its LOCK file
        'staticGlobalSkip' => ['owner' => 'linked', 'view' => 'globalSkip', 'by' => ['lock'],
            'keys' => ['{lock}'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'database', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'staticSegWrites' => ['owner' => 'linked', 'view' => 'segWrites', 'by' => ['lock'],
            'keys' => ['{lock}'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'database', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'inner-shard', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'database', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'decodeDue' => ['owner' => 'runtime', 'by' => ['lock'],
            'keys' => ['{lock}'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'uncheckpointed' => ['owner' => 'runtime', 'by' => ['lock'],
            'keys' => ['{lock}'],
            'drops' => ['invalidateDbCaches' => 'database', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'inner-written',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'staticGenerations' => ['owner' => 'linked', 'view' => 'generations', 'by' => ['lock'],
            'keys' => ['{lock}'],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'renewed', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        // (their values are read by the functions themselves: the engine's are left in place)
        'staticCurrentGenerations' => ['owner' => 'linked', 'view' => 'currentGenerations', 'by' => ['lock'],
            'keys' => [],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'database', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'staticFormatRecords' => ['owner' => 'linked', 'view' => 'formatRecords', 'by' => ['lock'],
            'keys' => [],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'database', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'parsedLockStates' => ['owner' => 'runtime', 'by' => ['lock'],
            'keys' => ['{lock}'],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'renewed', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'all']],
        'unlockedLooks' => ['owner' => 'runtime', 'by' => ['lock'],
            'keys' => ['{lock}'],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        'lockHandles' => ['owner' => 'runtime', 'by' => ['handles'],
            'keys' => [],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        'turnstiles' => ['owner' => 'runtime', 'by' => ['handles'],
            'keys' => [],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        // -- What is worked out from a name, a key, a directory or a setting
        'staticHashCache' => ['owner' => 'linked', 'view' => 'hashCache', 'by' => ['name'],
            'keys' => ['{fp}|{name}'],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        'staticSanitizeCache' => ['owner' => 'runtime', 'by' => ['name'],
            'keys' => ['{name}'],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        'dbHomes' => ['owner' => 'kernel', 'by' => ['name'],
            'keys' => [],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'keep']],
        'lockPaths' => ['owner' => 'kernel', 'by' => ['name'],
            'keys' => [],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'keep']],
        'genPaths' => ['owner' => 'kernel', 'by' => ['name'],
            'keys' => [],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'database', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'idle', 'clearStaticCache' => 'keep']],
        'keyFingerprint' => ['owner' => 'kernel', 'by' => ['process'], 'keys' => [], 'drops' => self::KEPT],
        'storeState' => ['owner' => 'runtime', 'by' => ['process'],
            'keys' => [],
            'drops' => ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
                'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
                'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'all']],
        'indexTokens' => ['owner' => 'runtime', 'by' => ['process'], 'keys' => [], 'drops' => self::KEPT],
        'configLoaded' => ['owner' => 'runtime', 'by' => ['process'], 'keys' => [], 'drops' => self::KEPT],
        'configData' => ['owner' => 'runtime', 'by' => ['process'], 'keys' => [], 'drops' => self::KEPT],
        'configFilePath' => ['owner' => 'runtime', 'by' => ['process'], 'keys' => [], 'drops' => self::KEPT],
        'configFileDir' => ['owner' => 'runtime', 'by' => ['process'], 'keys' => [], 'drops' => self::KEPT],
        'memoryLimitSetting' => ['owner' => 'runtime', 'by' => ['process'], 'keys' => [], 'drops' => self::KEPT],
        'memoryLimitHalf' => ['owner' => 'runtime', 'by' => ['process'], 'keys' => [], 'drops' => self::KEPT],
    ];

    /** Kept by every function (a process-wide value: noneDB::clearConfigCache() drops the configuration's) */
    private const KEPT = ['invalidateDbCaches' => 'keep', 'refreshDbCaches' => 'keep', 'invalidateWrittenSegments' => 'keep',
        'forgetShards' => 'keep', 'forgetDatabaseLayout' => 'keep', 'bumpEpoch' => 'keep', 'evictCaches' => 'keep',
        'forgetIdleDatabases' => 'keep', 'clearStaticCache' => 'keep'];

    /**
     * Everything else the Runtime ('runtime') and a Kernel ('kernel') hold besides the services: name => [owner, what
     * it is]. None of it is derived from a file and believed later.
     */
    public const NOT_CACHES = [
        'configFile' => ['runtime', 'a setting: the name of the configuration file'],
        'placeholderKeys' => ['runtime', 'a constant list: the placeholder keys that are refused'],
        'secretKeys' => ['runtime', 'the secret key of every instance (kept outside the instances so that a dump shows none)'],
        'flushingNow' => ['runtime', 'state: the write buffers being flushed (no flush inside a flush)'],
        'pendingRecoveryEvents' => ['runtime', 'state: what a reader found, until the next writer logs it (no file says it)'],
        'indexStats' => ['runtime', 'counters of the test build'],
        'staticCacheEnabled' => ['runtime', 'a setting: the static cache switch'],
        'lockRegistry' => ['runtime', 'state: the lock sessions that are open'],
        'turnstileFlocks' => ['runtime', 'a counter of the test build'],
        'sessionCounter' => ['runtime', 'a counter: the id of the latest lock session'],
        'sessionLimit' => ['runtime', 'state of the lock session: its cache limit, worked out once per session'],
        'sessionNear' => ['runtime', 'state of the lock session: where its peak is near memory_limit, worked out once per session'],
        'shutdownCleanupRegistered' => ['runtime', 'state: the shutdown function is registered'],
        'segmentPairTests' => ['runtime', 'a counter of the test build'],
        'geometryValidations' => ['runtime', 'a counter of the test build'],
        'segmentReads' => ['runtime', 'a counter of the test build'],
        'directoryListings' => ['runtime', 'a counter of the test build'],
        'pointEdgeTests' => ['runtime', 'a counter of the test build'],
        'sweepBudget' => ['runtime', 'a setting of the test build'],
        'mbstringFn' => ['runtime', 'a hook of the test build'],
        'exactMapRecords' => ['runtime', 'a setting of the test build'],
        'sortRunBytes' => ['runtime', 'a setting of the test build'],
        'sapi' => ['runtime', 'a setting of the test build'],
        'syncFn' => ['runtime', 'a hook of the test build'],
        'flushFn' => ['runtime', 'a hook of the test build'],
        'writeFn' => ['runtime', 'a hook of the test build'],
        'renameFn' => ['runtime', 'a hook of the test build'],
        'sleepFn' => ['runtime', 'a hook of the test build'],
        'osFamily' => ['runtime', 'a setting of the test build'],
        'syncStats' => ['runtime', 'counters of getDurability()'],
        'metrics' => ['runtime', 'counters of getMetrics()'],
        'integrityChecks' => ['runtime', 'a report: the summary of the last checkIntegrity() of each database (getMetrics())'],
        'lastIntegrity' => ['runtime', 'a report: the summary of the last checkIntegrity() of the process'],
        'lastSyncError' => ['runtime', 'a report: the last failed sync'],
        'lastOperation' => ['runtime', 'a report: the outcome of the last write (getDurability())'],
        'noWrites' => ['runtime', 'state: checkIntegrity() runs'],
        'multiLock' => ['runtime', 'state: withSnapshot() runs'],
        'txn' => ['runtime', 'state: the transaction that runs'],
        'ownCacheLocks' => ['runtime', 'a count: the live instances with caches of their own'],
        'faultHook' => ['runtime', 'a hook of the test build'],
        'sessionHook' => ['runtime', 'a hook of the test build'],
        'cacheMemoryLimit' => ['runtime', 'a setting: the cache limit'],
        'cacheTick' => ['runtime', 'a counter: the tick of the last use of an entry'],
        'cacheGrew' => ['runtime', 'state: something was loaded since evictCaches() looked'],
        'databasesKept' => ['runtime', 'a count: the databases the process knew when it last forgot the idle ones'],
        'exactFloats' => ['runtime', 'state: the batch being encoded keeps exact floats'],
        'devModeNoticeShown' => ['runtime', 'state: the notice of the development mode was shown'],
        'storeLocks' => ['runtime', 'state: the STORE.LOCK locks the process holds'],
        'maintenanceDepth' => ['runtime', 'state: maintenance runs'],
        'rt' => ['kernel', 'the Runtime'],
        'linked' => ['kernel', 'which of its values are linked to the Runtime'],
        'dbDir' => ['kernel', 'a setting'],
        'autoCreateDB' => ['kernel', 'a setting'],
        'devMode' => ['kernel', 'a setting'],
        'shardingEnabled' => ['kernel', 'a setting'],
        'shardSize' => ['kernel', 'a setting'],
        'lockTimeout' => ['kernel', 'a setting'],
        'lockRetryDelay' => ['kernel', 'a setting'],
        'writerPriority' => ['kernel', 'a setting'],
        'bufferEnabled' => ['kernel', 'a setting'],
        'bufferSizeLimit' => ['kernel', 'a setting'],
        'bufferCountLimit' => ['kernel', 'a setting'],
        'bufferFlushInterval' => ['kernel', 'a setting'],
        'bufferAutoFlushOnShutdown' => ['kernel', 'a setting'],
        'bufferLastFlush' => ['kernel', 'state: when the instance flushed each buffer last (the flush interval counts from it)'],
        'shutdownHandlerRegistered' => ['kernel', 'state: the flush at shutdown is registered'],
        'autoCompactThreshold' => ['kernel', 'a setting'],
        'durable' => ['kernel', 'a setting'],
        'filePermissions' => ['kernel', 'a setting'],
        'directoryPermissions' => ['kernel', 'a setting'],
        'fieldIndexEnabled' => ['kernel', 'a setting'],
        'spatialIndexEnabled' => ['kernel', 'a setting'],
        'rtreeNodeSize' => ['kernel', 'a setting'],
        'appendMismatch' => ['kernel', 'state: the last append found another size than it expected'],
        'indexedCandidates' => ['kernel', 'state of the spatial query that runs: the keys an R-tree gave it in one segment'],
        'cloneSourceId' => ['kernel', 'state: the instance this one is a clone of'],
    ];
}
