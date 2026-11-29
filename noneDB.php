<?php

/*
 * https://github.com/orhanayd/noneDB
 *
 * first this project start date 15.11.2018
 * noneDB - 20.08.2019 -- Orhan AYDOĞDU
 * OPEN SOURCE <3
 * please read firstly noneDB documents if your data is important ::)))
 * but every data is important for us <3
 * created with love <3  || ORHAN AYDOGDU || www.orhanaydogdu.com.tr || info@orhanaydogdu.com.tr
 * Respect for Labour - Emeğe Saygı
 */
namespace noneDB\Internal\Cache {




final class Runtime
{
    private static $instance = null;

    public static function get(): self
    {
        return self::$instance ?? (self::$instance = new self());
    }



    public $configFile = '.nonedb';
    public $configLoaded = false;
    public $configData = null;
    public $configFilePath = null;
    public $configFileDir = null;


    public $placeholderKeys = [
        'CHANGE_THIS_TO_A_SECURE_RANDOM_STRING',
        'YOUR_SECURE_RANDOM_STRING',
        'YOUR_SECURE_RANDOM_STRING_HERE',
        'GENERATE_UNIQUE_64_CHAR_STRING',
        'your_secure_key',
        'your_key',
        'nonedb_123',
    ];


    public $secretKeys = [];
    public $bufferCounts = [];
    public $bufferEnds = [];
    public $flushingNow = [];


    public $staticIndexCache = [];
    public $staticVerifiedIndexes = [];
    public $pendingRecoveryEvents = [];
    public $uncheckpointed = [];
    public $decodeDue = [];
    public $staticGenerationFiles = [];
    public $staticMetaCache = [];
    public $staticHashCache = [];
    public $staticSanitizeCache = [];
    public $staticFieldIndexCache = [];
    public $staticSpatialIndexCache = [];
    public $staticGlobalSpatialIndexCache = [];
    public $staticGenerations = [];
    public $staticCacheEnabled = true;


    public $lockRegistry = [];
    public $lockHandles = [];
    public $turnstiles = [];
    public $sessionCounter = 0;
    public $sessionLimit = null;
    public $sessionNear = null;
    public $shutdownCleanupRegistered = false;
    public $syncStats = ['file' => 0, 'dir' => 0, 'failed' => 0];

    public $metrics = ['hits' => 0, 'misses' => 0, 'evictions' => 0, 'pages' => 0, 'bytes' => 0, 'checkpoints' => 0,
        'checkpointSeconds' => 0.0, 'compactions' => 0, 'compactionSeconds' => 0.0, 'locks' => 0, 'lockWaits' => 0,
        'lockWaitSeconds' => 0.0, 'lockTimeouts' => 0, 'recoveryEvents' => 0, 'recoveryActions' => []];
    public $integrityChecks = [];
    public $lastIntegrity = null;
    public $lastSyncError = null;
    public $lastOperation = null;
    public $noWrites = 0;
    public $multiLock = 0;
    public $txn = null;
    public $ownCacheLocks = 0;



    public $cacheMemoryLimit = null;
    public $memoryLimitSetting = null;
    public $memoryLimitHalf = 0;
    public $cacheTouch = [];
    public $cacheTick = 0;
    public $cacheGrew = false;
    public $databasesKept = 0;
    public $exactFloats = false;
    public $staticDataSizes = [];
    public $staticGlobalSkip = [];
    public $staticSegWrites = [];
    public $staticDataEpochs = [];
    public $staticShardFilesUpTo = [];
    public $secondaryChecked = [];
    public $tailCache = [];
    public $indexTokens = [];
    public $staticWritableIndexes = [];

    public $devModeNoticeShown = false;

    public $storeState = [];
    public $storeLocks = [];
    public $maintenanceDepth = 0;
    public $staticCurrentGenerations = [];
    public $staticFormatRecords = [];

    public $parsedLockStates = [];
    public $unlockedLooks = [];

}
}
namespace noneDB\Internal\Core {

use function array_fill_keys, get_object_vars, is_object;

use noneDB\Internal\Cache\Runtime;




final class Kernel
{

    public $rt;

    public $linked = [];

    public $config;

    public $cache;

    public $store;

    public $layout;

    public $segments;

    public $checkpoints;

    public $records;

    public $writer;

    public $buffer;

    public $locks;

    public $snapshot;

    public $scope;

    public $recoveryLog;

    public $recovery;

    public $txnJournal;

    public $io;

    public $sync;

    public $shardMeta;

    public $shardRouter;

    public $layoutSwitch;

    public $shardInfo;

    public $secondary;

    public $fieldIndex;

    public $globalFieldIndex;

    public $fieldIndexApi;

    public $geoJson;

    public $geometry;

    public $rtree;

    public $spatialIndexApi;

    public $findFilter;

    public $values;

    public $planner;

    public $queryMethods;

    public $aggregation;

    public $utility;

    public $spatialQueries;

    public $crud;

    public $transaction;

    public $db;

    public $integrity;

    public $metrics;

    public $maintenance;

    public $compaction;

    public $keyMaintenance;

    public $backupRestore;

    public $rules;

    public $unique;

    public $ttl;


    public $dbDir = null;
    public $autoCreateDB = true;
    public $devMode = false;


    public $shardingEnabled = true;
    public $shardSize = 10000;


    public $lockTimeout = 5;
    public $lockRetryDelay = 10000;
    public $writerPriority = false;


    public $bufferEnabled = false;
    public $bufferSizeLimit = 1048576;
    public $bufferCountLimit = 10000;
    public $bufferFlushInterval = 30;
    public $bufferAutoFlushOnShutdown = true;


    public $bufferLastFlush = [];
    public $shutdownHandlerRegistered = false;



    public $hashCache = [];
    public $metaCache = [];


    public $indexCache = [];
    public $verifiedIndexes = [];
    public $generationFiles = [];


    public $autoCompactThreshold = 0.3;
    public $generations = [];


    public $durable = false;


    public $filePermissions = 0640;
    public $directoryPermissions = 0750;


    public $fieldIndexEnabled = true;
    public $fieldIndexCache = [];


    public $spatialIndexEnabled = true;
    public $spatialIndexCache = [];
    public $globalSpatialIndexCache = [];
    public $rtreeNodeSize = 32;
    public $appendMismatch = false;
    public $dataSizes = [];
    public $dataEpochs = [];
    public $shardFilesUpTo = [];
    public $globalSkip = [];
    public $segWrites = [];
    public $writableIndexes = [];
    public $indexedCandidates = [];

    public $keyFingerprint = null;

    public $cloneSourceId = null;








    public $currentGenerations = [];
    public $formatRecords = [];

    public $dbHomes = [];
    public $lockPaths = [];
    public $genPaths = [];






    public static $instances = [];


    public const SERVICES = [
        'config' => \noneDB\Internal\Config\Configuration::class,
        'cache' => \noneDB\Internal\Cache\CacheManager::class,
        'store' => \noneDB\Internal\Storage\StoreRecord::class,
        'layout' => \noneDB\Internal\Storage\Layout::class,
        'segments' => \noneDB\Internal\Storage\Segments::class,
        'checkpoints' => \noneDB\Internal\Storage\Checkpoints::class,
        'records' => \noneDB\Internal\Storage\RecordIO::class,
        'writer' => \noneDB\Internal\Storage\Writer::class,
        'buffer' => \noneDB\Internal\Storage\Buffer::class,
        'locks' => \noneDB\Internal\Concurrency\LockManager::class,
        'snapshot' => \noneDB\Internal\Concurrency\Snapshot::class,
        'scope' => \noneDB\Internal\Recovery\RollbackScope::class,
        'recoveryLog' => \noneDB\Internal\Recovery\RecoveryLog::class,
        'recovery' => \noneDB\Internal\Recovery\Recovery::class,
        'txnJournal' => \noneDB\Internal\Recovery\TxnJournal::class,
        'io' => \noneDB\Internal\Durability\FileIO::class,
        'sync' => \noneDB\Internal\Durability\Sync::class,
        'shardMeta' => \noneDB\Internal\Sharding\ShardMeta::class,
        'shardRouter' => \noneDB\Internal\Sharding\ShardRouter::class,
        'layoutSwitch' => \noneDB\Internal\Sharding\LayoutSwitch::class,
        'shardInfo' => \noneDB\Internal\Sharding\ShardInfo::class,
        'secondary' => \noneDB\Internal\Index\SecondaryFiles::class,
        'fieldIndex' => \noneDB\Internal\Index\FieldIndex::class,
        'globalFieldIndex' => \noneDB\Internal\Index\GlobalFieldIndex::class,
        'fieldIndexApi' => \noneDB\Internal\Index\FieldIndexApi::class,
        'geoJson' => \noneDB\Internal\Index\Spatial\GeoJson::class,
        'geometry' => \noneDB\Internal\Index\Spatial\Geometry::class,
        'rtree' => \noneDB\Internal\Index\Spatial\RTree::class,
        'spatialIndexApi' => \noneDB\Internal\Index\Spatial\SpatialIndexApi::class,
        'findFilter' => \noneDB\Internal\Query\FindFilter::class,
        'values' => \noneDB\Internal\Query\Values::class,
        'planner' => \noneDB\Internal\Query\Planner::class,
        'queryMethods' => \noneDB\Internal\Query\QueryMethods::class,
        'aggregation' => \noneDB\Internal\Query\Aggregation::class,
        'utility' => \noneDB\Internal\Query\Utility::class,
        'spatialQueries' => \noneDB\Internal\Query\SpatialQueries::class,
        'crud' => \noneDB\Internal\Core\Crud::class,
        'transaction' => \noneDB\Internal\Core\Transaction::class,
        'db' => \noneDB\Internal\Core\DatabaseOps::class,
        'integrity' => \noneDB\Internal\Diagnostics\Integrity::class,
        'metrics' => \noneDB\Internal\Diagnostics\Metrics::class,
        'maintenance' => \noneDB\Internal\Maintenance\Maintenance::class,
        'compaction' => \noneDB\Internal\Maintenance\Compaction::class,
        'keyMaintenance' => \noneDB\Internal\Maintenance\KeyMaintenance::class,
        'backupRestore' => \noneDB\Internal\Maintenance\BackupRestore::class,
        'rules' => \noneDB\Internal\Rules\Rules::class,
        'unique' => \noneDB\Internal\Rules\Unique::class,
        'ttl' => \noneDB\Internal\Rules\Ttl::class,
    ];

    public function __construct($config = null)
    {
        $this->rt = Runtime::get();
        unset($this->config, $this->cache, $this->store, $this->layout, $this->segments, $this->checkpoints, $this->records, $this->writer, $this->buffer, $this->locks, $this->snapshot, $this->scope, $this->recoveryLog, $this->recovery, $this->txnJournal, $this->io, $this->sync, $this->shardMeta, $this->shardRouter, $this->layoutSwitch, $this->shardInfo, $this->secondary, $this->fieldIndex, $this->globalFieldIndex, $this->fieldIndexApi, $this->geoJson, $this->geometry, $this->rtree, $this->spatialIndexApi, $this->findFilter, $this->values, $this->planner, $this->queryMethods, $this->aggregation, $this->utility, $this->spatialQueries, $this->crud, $this->transaction, $this->db, $this->integrity, $this->metrics, $this->maintenance, $this->compaction, $this->keyMaintenance, $this->backupRestore, $this->rules, $this->unique, $this->ttl);
        $this->linkCaches();
        $this->config->initialize($config);
    }





    public function __get(string $name)
    {
        $class = self::SERVICES[$name] ?? null;
        if ($class === null) {
            throw new \LogicException('noneDB: no service ' . $name);
        }
        $service = new $class($this);
        $this->$name = $service;
        $service->bind();
        return $service;
    }




    private function linkCaches(): void
    {
        $rt = $this->rt;

        if ($rt->staticCacheEnabled) {
            $this->indexCache = &$rt->staticIndexCache;
            $this->verifiedIndexes = &$rt->staticVerifiedIndexes;
            $this->generationFiles = &$rt->staticGenerationFiles;
            $this->metaCache = &$rt->staticMetaCache;
            $this->hashCache = &$rt->staticHashCache;
            $this->fieldIndexCache = &$rt->staticFieldIndexCache;
            $this->spatialIndexCache = &$rt->staticSpatialIndexCache;
            $this->globalSpatialIndexCache = &$rt->staticGlobalSpatialIndexCache;
            $this->generations = &$rt->staticGenerations;
            $this->writableIndexes = &$rt->staticWritableIndexes;
            $this->dataSizes = &$rt->staticDataSizes;
            $this->globalSkip = &$rt->staticGlobalSkip;
            $this->segWrites = &$rt->staticSegWrites;
            $this->dataEpochs = &$rt->staticDataEpochs;
            $this->shardFilesUpTo = &$rt->staticShardFilesUpTo;
            $this->currentGenerations = &$rt->staticCurrentGenerations;
            $this->formatRecords = &$rt->staticFormatRecords;
            $this->linked = array_fill_keys(['indexCache', 'verifiedIndexes', 'generationFiles', 'metaCache', 'hashCache', 'fieldIndexCache', 'spatialIndexCache', 'globalSpatialIndexCache', 'generations', 'writableIndexes', 'dataSizes', 'globalSkip', 'segWrites', 'dataEpochs', 'shardFilesUpTo', 'currentGenerations', 'formatRecords'], true);
        }
    }

    private function unsetServices(): void
    {
        unset($this->config, $this->cache, $this->store, $this->layout, $this->segments, $this->checkpoints, $this->records, $this->writer, $this->buffer, $this->locks, $this->snapshot, $this->scope, $this->recoveryLog, $this->recovery, $this->txnJournal, $this->io, $this->sync, $this->shardMeta, $this->shardRouter, $this->layoutSwitch, $this->shardInfo, $this->secondary, $this->fieldIndex, $this->globalFieldIndex, $this->fieldIndexApi, $this->geoJson, $this->geometry, $this->rtree, $this->spatialIndexApi, $this->findFilter, $this->values, $this->planner, $this->queryMethods, $this->aggregation, $this->utility, $this->spatialQueries, $this->crud, $this->transaction, $this->db, $this->integrity, $this->metrics, $this->maintenance, $this->compaction, $this->keyMaintenance, $this->backupRestore, $this->rules, $this->unique, $this->ttl);
    }





    public function cloneKernel(): self
    {
        $copy = clone $this;


        foreach (get_object_vars($this) as $name => $value) {
            if ($name === 'rt' || is_object($value) || isset($this->linked[$name])) {
                continue;
            }
            unset($copy->$name);
            $copy->$name = $value;
        }
        $copy->unsetServices();
        $copy->config->cloned();
        return $copy;
    }






    public function release(): void
    {
        foreach (self::SERVICES as $name => $class) {
            if (isset($this->$name)) {
                $this->$name->unbind();
                $this->$name = null;
            }
        }
    }




    public static function of(\noneDB $db): self
    {
        static $id = null;
        $id = $id ?? \Closure::bind(function (\noneDB $db) {
            return $db->id;
        }, null, \noneDB::class);
        return self::$instances[$id($db)];
    }
}
}
namespace noneDB\Internal\Cache {

use function array_fill_keys, array_keys, count, fclose, gc_mem_caches, hash_hmac, ini_get, intdiv, is_array, max,
memory_get_peak_usage, memory_get_usage, min, preg_match, strlen, strncmp, strrpos, strtolower, substr, trim, usort;

use const PHP_INT_MAX;




final class CacheManager
{

    private $k;

    private $rt;

    private $dataEpochs;
    private $dataSizes;
    private $fieldIndexCache;
    private $generationFiles;
    private $globalSkip;
    private $globalSpatialIndexCache;
    private $indexCache;
    private $keyFingerprint;
    private $metaCache;
    private $segWrites;
    private $shardFilesUpTo;
    private $spatialIndexCache;
    private $verifiedIndexes;
    private $bufferCounts;
    private $bufferEnds;
    private $cacheGrew;
    private $cacheTouch;
    private $decodeDue;
    private $uncheckpointed;
    private $writableIndexes;
    private $sessionLimit;
    private $sessionNear;
    private $lockRegistry;
    private $metrics;
    private $secondaryChecked;
    private $staticCacheEnabled;
    private $staticVerifiedIndexes;
    private $staticWritableIndexes;
    private $tailCache;
    private $config;
    private $layout;
    private $locks;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->config, $this->layout, $this->locks);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->dataEpochs = &$k->dataEpochs;
        $this->dataSizes = &$k->dataSizes;
        $this->fieldIndexCache = &$k->fieldIndexCache;
        $this->globalSkip = &$k->globalSkip;
        $this->generationFiles = &$k->generationFiles;
        $this->globalSpatialIndexCache = &$k->globalSpatialIndexCache;
        $this->indexCache = &$k->indexCache;
        $this->keyFingerprint = &$k->keyFingerprint;
        $this->metaCache = &$k->metaCache;
        $this->segWrites = &$k->segWrites;
        $this->shardFilesUpTo = &$k->shardFilesUpTo;
        $this->spatialIndexCache = &$k->spatialIndexCache;
        $this->verifiedIndexes = &$k->verifiedIndexes;
        $this->bufferCounts = &$rt->bufferCounts;
        $this->bufferEnds = &$rt->bufferEnds;
        $this->cacheGrew = &$rt->cacheGrew;
        $this->cacheTouch = &$rt->cacheTouch;
        $this->decodeDue = &$rt->decodeDue;
        $this->uncheckpointed = &$rt->uncheckpointed;
        $this->writableIndexes = &$k->writableIndexes;
        $this->sessionLimit = &$rt->sessionLimit;
        $this->sessionNear = &$rt->sessionNear;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->metrics = &$rt->metrics;
        $this->secondaryChecked = &$rt->secondaryChecked;
        $this->staticCacheEnabled = &$rt->staticCacheEnabled;
        $this->staticVerifiedIndexes = &$rt->staticVerifiedIndexes;
        $this->staticWritableIndexes = &$rt->staticWritableIndexes;
        $this->tailCache = &$rt->tailCache;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->config = null;
        $this->layout = null;
        $this->locks = null;
        $this->k = null;
        $this->rt = null;
    }




    public function getKeyFingerprint()
    {
        if ($this->keyFingerprint === null) {
            $this->keyFingerprint = substr(hash_hmac('sha256', 'nonedb4/cache-key', (string)$this->config->getSecretKey()), 0, 16);
        }
        return $this->keyFingerprint;
    }





    public static function clearStaticCache()
    {
        \noneDB\Internal\Cache\Runtime::get()->staticIndexCache = [];
        \noneDB\Internal\Cache\Runtime::get()->staticVerifiedIndexes = [];
        \noneDB\Internal\Cache\Runtime::get()->uncheckpointed = [];
        \noneDB\Internal\Cache\Runtime::get()->decodeDue = [];
        \noneDB\Internal\Cache\Runtime::get()->staticGenerationFiles = [];
        \noneDB\Internal\Cache\Runtime::get()->staticMetaCache = [];
        \noneDB\Internal\Cache\Runtime::get()->staticHashCache = [];
        \noneDB\Internal\Cache\Runtime::get()->staticSanitizeCache = [];
        \noneDB\Internal\Cache\Runtime::get()->staticFieldIndexCache = [];
        \noneDB\Internal\Cache\Runtime::get()->staticSpatialIndexCache = [];
        \noneDB\Internal\Cache\Runtime::get()->staticGlobalSpatialIndexCache = [];
        \noneDB\Internal\Cache\Runtime::get()->staticGenerations = [];
        \noneDB\Internal\Cache\Runtime::get()->staticCurrentGenerations = [];
        \noneDB\Internal\Cache\Runtime::get()->staticFormatRecords = [];
        \noneDB\Internal\Cache\Runtime::get()->storeState = [];
        \noneDB\Internal\Cache\Runtime::get()->parsedLockStates = [];
        \noneDB\Internal\Cache\Runtime::get()->unlockedLooks = [];
        \noneDB\Internal\Cache\Runtime::get()->bufferCounts = [];
        \noneDB\Internal\Cache\Runtime::get()->bufferEnds = [];
        \noneDB\Internal\Cache\Runtime::get()->staticWritableIndexes = [];
        \noneDB\Internal\Cache\Runtime::get()->staticDataSizes = [];
        \noneDB\Internal\Cache\Runtime::get()->staticGlobalSkip = [];
        \noneDB\Internal\Cache\Runtime::get()->staticSegWrites = [];
        \noneDB\Internal\Cache\Runtime::get()->staticDataEpochs = [];
        \noneDB\Internal\Cache\Runtime::get()->staticShardFilesUpTo = [];
        \noneDB\Internal\Cache\Runtime::get()->secondaryChecked = [];
        \noneDB\Internal\Cache\Runtime::get()->cacheTouch = [];
        \noneDB\Internal\Cache\Runtime::get()->tailCache = [];
        \noneDB\Internal\Cache\Runtime::get()->databasesKept = 0;
        foreach (\noneDB\Internal\Cache\Runtime::get()->lockHandles as $handle) {
            @fclose($handle['fp']);
        }
        \noneDB\Internal\Cache\Runtime::get()->lockHandles = [];
        foreach (\noneDB\Internal\Cache\Runtime::get()->turnstiles as $handle) {
            @fclose($handle['fp']);
        }
        \noneDB\Internal\Cache\Runtime::get()->turnstiles = [];
    }





    public static function disableStaticCache()
    {
        \noneDB\Internal\Cache\Runtime::get()->staticCacheEnabled = false;
    }





    public static function enableStaticCache()
    {
        \noneDB\Internal\Cache\Runtime::get()->staticCacheEnabled = true;
    }






    public static function cacheLimitBytes()
    {
        $rt = \noneDB\Internal\Cache\Runtime::get();
        return $rt->cacheMemoryLimit ?? self::memoryLimitHalf();
    }




    public static function memoryLimitHalf()
    {
        $rt = \noneDB\Internal\Cache\Runtime::get();
        $setting = (string)ini_get('memory_limit');
        if ($setting !== $rt->memoryLimitSetting) {

            $ini = strtolower(trim($setting));
            $bytes = (int)$ini;
            $unit = substr($ini, -1);
            $bytes *= $unit === 'g' ? 1073741824 : ($unit === 'm' ? 1048576 : ($unit === 'k' ? 1024 : 1));
            $rt->memoryLimitSetting = $setting;
            $rt->memoryLimitHalf = $bytes <= 0 ? 0 : intdiv($bytes, 2);
        }
        return $rt->memoryLimitHalf;
    }












    public function evictCaches($within = false)
    {
        $limit = self::cacheLimitBytes();
        $target = $within ? intdiv(3 * $limit, 4) : $limit;
        if (memory_get_usage() <= $target) {
            return;
        }
        $pending = [];
        foreach ($this->lockRegistry as $entry) {
            $pending += $entry['globals'];
        }




        $entries = [];
        foreach (self::INDEXES as $name) {
            foreach ($this->rt->$name as $key => $unused) {
                if (!isset($pending[$key])) {
                    $entries[] = [$this->cacheTouch[$key] ?? 0, $name, $key];
                }
            }
        }


        foreach ($this->tailCache as $key => $tail) {
            $entries[] = [$tail[7], 'tailCache', $key];
        }
        usort($entries, function ($a, $b) {
            return $a[0] <=> $b[0];
        });
        foreach ($entries as [, $name, $key]) {
            unset($this->rt->$name[$key]);
            if ($name === 'staticIndexCache') {
                unset($this->staticVerifiedIndexes[$key], $this->staticWritableIndexes[$key]);
            }
            if ($name !== 'tailCache') {
                unset($this->cacheTouch[$key]);
            }
            $this->metrics['evictions']++;
            if (memory_get_usage() <= $target) {
                break;
            }
        }



        if (!$within && count($this->rt->staticGenerations) >= max(self::DATABASES_KNOWN, 2 * $this->rt->databasesKept)) {
            $this->forgetIdleDatabases();
        }
    }


    private const INDEXES = ['staticIndexCache', 'staticFieldIndexCache', 'staticSpatialIndexCache', 'staticGlobalSpatialIndexCache'];


    private const DATABASES_KNOWN = 2 * \noneDB\Internal\Concurrency\LockManager::LOCK_HANDLE_LIMIT;







    private const OF_A_DATABASE = [
        'parsedLockStates', 'staticGenerations', 'staticCurrentGenerations', 'staticFormatRecords', 'staticMetaCache',
        'staticGenerationFiles', 'staticShardFilesUpTo', 'staticVerifiedIndexes',
        'staticWritableIndexes', 'staticDataSizes', 'staticDataEpochs', 'secondaryChecked', 'tailCache',
        'staticGlobalSkip', 'staticSegWrites', 'bufferCounts', 'bufferEnds', 'cacheTouch', 'uncheckpointed', 'decodeDue',
    ];








    private function forgetIdleDatabases()
    {
        $rt = $this->rt;
        $kept = [];
        foreach ($rt->lockHandles as $lockPath => $unused) {
            $kept[substr($lockPath, 0, -4)] = true;
        }

        foreach (self::INDEXES as $name) {
            foreach ($rt->$name as $key => $unused) {
                $kept[substr($key, 0, strrpos($key, '.ndb4/') + 6)] = true;
            }
        }
        foreach (self::OF_A_DATABASE as $name) {
            foreach ($rt->$name as $key => $unused) {
                if (!isset($kept[substr($key, 0, strrpos($key, '.ndb4/') + 6)])) {
                    unset($rt->$name[$key]);
                }
            }
        }


        foreach (\noneDB\Internal\Core\Kernel::$instances as $kernel) {
            foreach ($kernel->dbHomes as $dbname => $home) {
                if (!isset($kept[$home])) {
                    unset($kernel->dbHomes[$dbname], $kernel->lockPaths[$dbname]);
                }
            }
            foreach ($kernel->genPaths as $dbname => $paths) {
                if (!isset($kept[substr($paths['dir'], 0, strrpos($paths['dir'], '.ndb4/') + 6)])) {
                    unset($kernel->genPaths[$dbname]);
                }
            }
        }
        $rt->databasesKept = count($rt->staticGenerations);
    }




    public function noteIndexRead($bytes, $pages = null)
    {
        $this->metrics['bytes'] += $bytes;
        $this->metrics['pages'] += $pages ?? intdiv($bytes + 4095, 4096);
    }





    public static function decodeFits($bytes)
    {
        $limit = self::cacheLimitBytes();
        return $limit <= 0 || memory_get_usage() + $bytes <= intdiv($limit, 2);
    }


    private $betweenFloor = 0;


    private $heldFloor = 0;














    public function evictBetweenSegments()
    {
        if (!$this->staticCacheEnabled) {
            return;
        }
        $limit = $this->sessionLimit ?? ($this->sessionLimit = self::cacheLimitBytes());
        if ($limit <= 0) {
            return;
        }
        $used = memory_get_usage();
        $this->betweenFloor = min($this->betweenFloor, $used);
        $quarter = intdiv($limit, 4);
        $over = $used > $limit && $used > $this->betweenFloor + $quarter;
        $near = memory_get_peak_usage(true) > ($this->sessionNear ?? ($this->sessionNear = self::nearMemoryLimit()));
        if ($near) {
            $held = memory_get_usage(true);
            $this->heldFloor = min($this->heldFloor, $held);
            $over = $over || ($held > $limit && $held > $this->heldFloor + $quarter);
        }
        if (!$over) {
            return;
        }
        $this->cacheGrew = false;
        $this->evictCaches(true);
        $this->betweenFloor = memory_get_usage();
        if ($near) {
            gc_mem_caches();
            $this->heldFloor = memory_get_usage(true);
        }
    }




    private static function nearMemoryLimit()
    {
        $half = self::memoryLimitHalf();
        return $half > 0 ? intdiv(7 * $half, 4) : PHP_INT_MAX;
    }








    public function invalidateDbCaches($dbname, bool $grew = false)
    {
        $prefix = $this->layout->dbHome($dbname);
        $len = strlen($prefix);
        $caches = [
            &$this->indexCache, &$this->verifiedIndexes, &$this->generationFiles, &$this->metaCache,
            &$this->fieldIndexCache, &$this->spatialIndexCache,
            &$this->globalSpatialIndexCache, &$this->dataSizes, &$this->dataEpochs, &$this->shardFilesUpTo,
            &$this->secondaryChecked, &$this->tailCache,
        ];
        foreach ($caches as &$cache) {
            foreach (array_keys($cache) as $key) {
                if (strncmp((string)$key, $prefix, $len) === 0) {
                    unset($cache[$key]);
                }
            }
        }
        unset($cache);
        if (!$grew) {

            foreach ([&$this->cacheTouch, &$this->writableIndexes] as &$cache) {
                foreach (array_keys($cache) as $key) {
                    if (strncmp((string)$key, $prefix, $len) === 0) {
                        unset($cache[$key]);
                    }
                }
            }
            unset($cache, $this->decodeDue[$prefix . 'LOCK'], $this->uncheckpointed[$prefix . 'LOCK']);
        }
        $lockPath = $this->locks->getLockPath($dbname);
        unset($this->globalSkip[$lockPath], $this->segWrites[$lockPath]);

        foreach (array_keys($this->bufferCounts + $this->bufferEnds) as $key) {
            if (strncmp((string)$key, $prefix, $len) === 0) {
                unset($this->bufferCounts[$key], $this->bufferEnds[$key]);
            }
        }
    }






    public function segmentsOf($dbname, array $files)
    {
        $gen = $this->layout->genDir($dbname);
        $len = strlen($gen);
        $names = [];
        foreach ($files as $file) {
            if (strncmp((string)$file, $gen, $len) !== 0 || preg_match('~\Gsegments/(main|s\d+)\.jsonl$~D', (string)$file, $m, 0, $len) !== 1) {
                return null;
            }
            $names[$m[1]] = true;
        }
        return $names;
    }













    public function invalidateWrittenSegments($dbname, ?array $written)
    {
        if ($written === null) {
            $this->invalidateDbCaches($dbname);
            return;
        }
        $prefix = $this->layout->dbHome($dbname);
        $len = strlen($prefix);
        $gen = $this->layout->genDir($dbname);
        $genLen = strlen($gen);
        $caches = [
            &$this->indexCache, &$this->verifiedIndexes, &$this->generationFiles, &$this->metaCache,
            &$this->fieldIndexCache, &$this->spatialIndexCache,
            &$this->globalSpatialIndexCache, &$this->dataSizes, &$this->dataEpochs, &$this->shardFilesUpTo,
            &$this->secondaryChecked, &$this->tailCache, &$this->cacheTouch, &$this->writableIndexes,
        ];
        foreach ($caches as &$cache) {
            foreach (array_keys($cache) as $key) {


                if (strncmp((string)$key, $prefix, $len) === 0
                    && (strncmp((string)$key, $gen, $genLen) !== 0
                        || preg_match('~\G(?:segments|indexes|spatial)/(main|s\d+)\.(?:jsonl|kix|[^./#]+\.(?:fx|rx))(?:#|$)~', (string)$key, $m, 0, $genLen) !== 1
                        || isset($written[$m[1]]))) {
                    unset($cache[$key]);
                }
            }
        }
        unset($cache);

        $lockPath = $this->locks->getLockPath($dbname);
        foreach ($this->uncheckpointed[$lockPath] ?? [] as $name => $shardId) {
            if (isset($written[\noneDB\Internal\Storage\Layout::segmentName($shardId)])) {
                unset($this->uncheckpointed[$lockPath][$name]);
            }
        }
    }









    public function forgetShards($dbname, array $shardIds)
    {
        $gen = $this->layout->genDir($dbname);
        $len = strlen($gen);
        $gone = array_fill_keys($shardIds, true);
        $caches = [&$this->indexCache, &$this->verifiedIndexes, &$this->writableIndexes, &$this->fieldIndexCache, &$this->cacheTouch];
        $lockPath = $this->locks->getLockPath($dbname);
        if (isset($this->segWrites[$lockPath]['paths'])) {
            $caches[] = &$this->segWrites[$lockPath]['paths'];
        }
        foreach ($caches as &$cache) {
            foreach (array_keys($cache) as $key) {


                if (strncmp((string)$key, $gen, $len) === 0
                    && preg_match('~\G(?:segments|indexes|spatial)/s(\d+)\.~', (string)$key, $file, 0, $len) === 1 && isset($gone[(int)$file[1]])) {
                    unset($cache[$key]);
                }
            }
        }
        unset($cache);
    }






    public function refreshDbCaches($dbname)
    {
        $prefix = $this->layout->dbHome($dbname);
        $len = strlen($prefix);


        $keep = [];
        foreach (['indexCache' => &$this->indexCache, 'fieldIndexCache' => &$this->fieldIndexCache,
                 'spatialIndexCache' => &$this->spatialIndexCache, 'dataEpochs' => &$this->dataEpochs,
                 'secondaryChecked' => &$this->secondaryChecked, 'tailCache' => &$this->tailCache] as $name => &$cache) {
            foreach ($cache as $key => $value) {
                if (strncmp((string)$key, $prefix, $len) === 0
                    && ($name !== 'fieldIndexCache' && $name !== 'spatialIndexCache' || (is_array($value) && isset($value['kind'])))) {
                    $keep[$name][$key] = $value;
                }
            }
        }
        unset($cache);
        $this->invalidateDbCaches($dbname, true);
        foreach ($keep['indexCache'] ?? [] as $key => $value) {
            $this->indexCache[$key] = $value;
        }
        foreach ($keep['fieldIndexCache'] ?? [] as $key => $value) {
            $this->fieldIndexCache[$key] = $value;
        }
        foreach ($keep['spatialIndexCache'] ?? [] as $key => $value) {
            $this->spatialIndexCache[$key] = $value;
        }
        foreach ($keep['dataEpochs'] ?? [] as $key => $value) {
            $this->dataEpochs[$key] = $value;
        }
        foreach ($keep['secondaryChecked'] ?? [] as $key => $value) {
            $this->secondaryChecked[$key] = $value;
        }
        foreach ($keep['tailCache'] ?? [] as $key => $value) {
            $this->tailCache[$key] = $value;
        }
    }
}
}
namespace noneDB\Internal\Concurrency {

use function array_key_exists, array_keys, array_shift, basename, bin2hex, clearstatcache, count, dirname, explode, fclose, fflush, flock,
fopen, fread, fseek, fstat, fwrite, getmypid, implode, in_array, is_dir, is_file, is_link, key, max,
microtime, min, mkdir, preg_match, random_bytes, reset, stat, str_pad, strlen, strncmp, strpos, strstr, substr,
trim, usleep;

use const INF, LOCK_EX, LOCK_NB, LOCK_SH, LOCK_UN;




final class LockManager
{

    private $k;

    private $rt;

    private $dataEpochs;
    private $dataSizes;
    private $dbDir;
    private $fieldIndexCache;
    private $formatRecords;
    private $durable;
    private $generations;
    private $globalSkip;
    private $globalSpatialIndexCache;
    private $lockPaths;
    private $lockRetryDelay;
    private $lockTimeout;
    private $ownCaches;
    private $segWrites;
    private $cacheGrew;
    private $decodeDue;
    private $keptHandles;
    private $lockHandles;
    private $lockRegistry;
    private $maintenanceDepth;
    private $metrics;
    private $multiLock;
    private $noWrites;
    private $parsedLockStates;
    private $secondaryChecked;
    private $sessionCounter;
    private $sessionLimit;
    private $sessionNear;
    private $staticCacheEnabled;
    private $storeLocks;
    private $storeState;
    private $unlockedLooks;
    private $tailCache;
    private $turnstiles;
    private $writerPriority;
    private $buffer;
    private $cache;
    private $checkpoints;
    private $globalFieldIndex;
    private $io;
    private $layout;
    private $recovery;
    private $rtree;
    private $scope;
    private $store;
    private $sync;
    private $txn;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->cache, $this->checkpoints, $this->globalFieldIndex, $this->io, $this->layout, $this->recovery, $this->rtree, $this->scope, $this->store, $this->sync, $this->txnJournal);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->dataEpochs = &$k->dataEpochs;
        $this->dataSizes = &$k->dataSizes;
        $this->dbDir = &$k->dbDir;
        $this->fieldIndexCache = &$k->fieldIndexCache;
        $this->formatRecords = &$k->formatRecords;
        $this->durable = &$k->durable;
        $this->generations = &$k->generations;
        if (empty($k->linked)) {
            $this->ownCaches = true;
            $rt->ownCacheLocks++;
        } else {


            $this->ownCaches = &$rt->ownCacheLocks;
        }
        $this->globalSkip = &$k->globalSkip;
        $this->globalSpatialIndexCache = &$k->globalSpatialIndexCache;
        $this->lockPaths = &$k->lockPaths;
        $this->lockRetryDelay = &$k->lockRetryDelay;
        $this->lockTimeout = &$k->lockTimeout;
        $this->segWrites = &$k->segWrites;
        $this->cacheGrew = &$rt->cacheGrew;
        $this->decodeDue = &$rt->decodeDue;
        $this->lockHandles = &$rt->lockHandles;
        $this->writerPriority = &$k->writerPriority;
        if ($this->writerPriority) {

            $this->keptHandles = [];
            $this->turnstiles = &$rt->turnstiles;
        } else {
            $this->keptHandles = &$rt->lockHandles;
        }
        $this->lockRegistry = &$rt->lockRegistry;
        $this->maintenanceDepth = &$rt->maintenanceDepth;
        $this->metrics = &$rt->metrics;
        $this->multiLock = &$rt->multiLock;
        $this->txn = &$rt->txn;
        $this->noWrites = &$rt->noWrites;
        $this->parsedLockStates = &$rt->parsedLockStates;
        $this->secondaryChecked = &$rt->secondaryChecked;
        $this->sessionCounter = &$rt->sessionCounter;
        $this->sessionLimit = &$rt->sessionLimit;
        $this->sessionNear = &$rt->sessionNear;
        $this->staticCacheEnabled = &$rt->staticCacheEnabled;
        $this->storeLocks = &$rt->storeLocks;
        $this->storeState = &$rt->storeState;
        $this->unlockedLooks = &$rt->unlockedLooks;
        $this->tailCache = &$rt->tailCache;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->cache = null;
        $this->checkpoints = null;
        $this->globalFieldIndex = null;
        $this->io = null;
        $this->layout = null;
        $this->recovery = null;
        $this->rtree = null;
        $this->scope = null;
        $this->store = null;
        $this->sync = null;
        $this->txnJournal = null;
        if ($this->ownCaches === true) {
            $this->rt->ownCacheLocks--;
            $this->ownCaches = false;
        }
        $this->k = null;
        $this->rt = null;
    }













    public function getLockPath($dbname)
    {
        if (!isset($this->lockPaths[$dbname])) {
            $this->layout->dbHome($dbname);
        }
        return $this->lockPaths[$dbname];
    }












    public function withLock($dbname, $exclusive, callable $fn, $op = 'write')
    {
        $path = $this->getLockPath($dbname);
        if ($exclusive && $this->multiLock > 0) {


            throw new \RuntimeException("noneDB: database '{$dbname}' needs maintenance before the snapshot", self::SNAPSHOT_RETRY);
        }

        if (isset($this->lockRegistry[$path])) {
            if (!empty($this->lockRegistry[$path]['lost'])) {
                throw new \RuntimeException("noneDB: the lock on database '{$dbname}' was lost (timed out while upgrading)", \noneDB::LOCK_FAILED);
            }
            if ($exclusive && $this->lockRegistry[$path]['mode'] !== LOCK_EX) {




                $this->flushPendingGlobals($dbname, $path);
                flock($this->lockRegistry[$path]['fp'], LOCK_UN);
                try {
                    if ($this->writerPriority) {
                        $this->acquireGated($this->lockRegistry[$path]['fp'], $path, LOCK_EX, $dbname);
                    } else {
                        $this->acquireFlock($this->lockRegistry[$path]['fp'], LOCK_EX, $dbname);
                    }
                } catch (\Throwable $e) {
                    $this->lockRegistry[$path]['lost'] = true;
                    throw $e;
                }
                $this->lockRegistry[$path]['mode'] = LOCK_EX;
                $this->loadLockState($dbname, $path);
                $this->prepareDb($dbname, $path);
            }
            if ($this->ownCaches) {
                return $this->joinSession($dbname, $path, $exclusive, $fn, $op);
            }
            $this->lockRegistry[$path]['depth']++;
            try {
                if ($exclusive && $this->lockRegistry[$path]['scope'] === null) {
                    return $this->scope->runWriteScope($dbname, $path, $fn, $op);
                }
                if ($op === 'read' && ($this->lockRegistry[$path]['epoch'] === null || !empty($this->lockRegistry[$path]['flags']['b']))) {
                    $this->buffer->flushPendingBuffers($dbname);
                }
                return $fn();
            } finally {
                $this->lockRegistry[$path]['depth']--;
            }
        }

        if ($this->txn !== null && !isset($this->txn['locks'][$path])) {

            throw \noneDB\Internal\Core\Transaction::notNamed($dbname);
        }



        if (!isset($this->formatRecords[$path]) && !isset($this->storeLocks[$this->dbDir])) {
            $this->store->openStore(false);
            clearstatcache(true, dirname($path) . '/FORMAT');
            if (!is_file(dirname($path) . '/FORMAT')) {
                return $this->withMissingDatabase($dbname, $exclusive, $fn, $op);
            }
        }
        try {
            return $this->lockSession($dbname, $path, $exclusive, $fn, !isset($this->storeLocks[$this->dbDir]), $op);
        } catch (\RuntimeException $e) {
            if ($e->getCode() !== self::DB_GONE && $e->getCode() !== self::DB_ABSENT) {
                throw $e;
            }
            return $this->withMissingDatabase($dbname, $exclusive, $fn, $op);
        }
    }






    private function withMissingDatabase($dbname, $exclusive, callable $fn, $op)
    {
        $path = $this->getLockPath($dbname);
        return $this->store->withStoreRevalidated($exclusive, function () use ($dbname, $exclusive, $fn, $path, $op) {
            clearstatcache(true, dirname($path));
            if (!is_dir(dirname($path))) {
                if (!$exclusive || !$this->store->storeExists()) {



                    if ($this->unlockedLooks !== false) {
                        if (count($this->unlockedLooks) >= \noneDB\Internal\Storage\StoreRecord::NAMES_KEPT) {
                            $this->unlockedLooks = false;
                        } else {
                            $this->unlockedLooks[$path] = true;
                        }
                    }
                    return $fn();
                }
                if (!@mkdir(dirname($path), 0750) && !is_dir(dirname($path))) {
                    throw new \RuntimeException("noneDB: cannot create the directory of database '{$dbname}'");
                }
                $this->io->setPermissions(dirname($path), true);
            }
            return $this->lockSession($dbname, $path, $exclusive, $fn, false, $op);
        });
    }





    private function lockSession($dbname, $path, $exclusive, callable $fn, $recheck, $op)
    {
        $mode = $exclusive ? LOCK_EX : LOCK_SH;
        $fp = $this->lockFile($path, $mode, $dbname);
        $this->sessionLimit = null;
        $this->sessionNear = null;
        $this->lockRegistry[$path] = [
            'fp' => $fp, 'mode' => $mode, 'depth' => 1, 'dbname' => $dbname,
            'gen' => 0, 'epoch' => null, 'flags' => [], 'bumped' => false, 'pending' => [],
            'scope' => null, 'rolledBack' => false, 'sid' => ++$this->sessionCounter, 'globals' => [], 'wrote' => false,
        ];



        $ok = false;
        try {
            $this->loadLockState($dbname, $path);
            try {
                $this->prepareDb($dbname, $path);
            } catch (\RuntimeException $e) {


                if ($op !== 'restore' || $e->getCode() !== \noneDB::FORMAT_DAMAGED) {
                    throw $e;
                }
                if ($this->txnJournal->unsettled($path)) {



                    $this->lockRegistry[$path]['bumped'] = true;
                }
            }
            if (isset($this->decodeDue[$path]) && $op !== 'rebuildIndex') {

                $this->checkpoints->decodeDueIndexes($path);
            }
            if ($recheck && !isset($this->formatRecords[$path]) && !$this->layout->dbPresent($dbname)) {
                throw new \RuntimeException("noneDB: database '{$dbname}' is absent", self::DB_ABSENT);
            }
            if ($op === 'read' && ($this->lockRegistry[$path]['epoch'] === null || !empty($this->lockRegistry[$path]['flags']['b']))) {
                $this->buffer->flushPendingBuffers($dbname);
            }
            $result = $exclusive ? $this->scope->runWriteScope($dbname, $path, $fn, $op) : $fn();
            $ok = true;
            return $result;
        } finally {
            try {
                if ($this->lockRegistry[$path]['mode'] === LOCK_EX) {
                    $this->finishWriteSession($dbname, $path, $ok);
                }
                $this->flushPendingGlobals($dbname, $path, $ok);
            } finally {
                $fp = $this->lockRegistry[$path]['fp'];
                unset($this->lockRegistry[$path]);
                flock($fp, LOCK_UN);
                $this->keepLockHandle($path, $fp);

                if ($this->cacheGrew && empty($this->lockRegistry)) {
                    $this->cacheGrew = false;
                    if ($this->staticCacheEnabled && \noneDB\Internal\Cache\CacheManager::cacheLimitBytes() > 0) {
                        $this->cache->evictCaches();
                    }
                }
            }
        }
    }





    private function finishWriteSession($dbname, $path, $ok)
    {
        if ($ok) {
            if (empty($this->lockRegistry[$path]['rolledBack'])) {
                $this->checkpoints->checkpointTouchedSegments($dbname, $path);
            }

            if (!empty($this->lockRegistry[$path]['flags']['j']) && empty($this->lockRegistry[$path]['rolledBack'])) {

                unset($this->lockRegistry[$path]['flags']['j']);
                $this->saveLockState($path);
            }
        } elseif (empty($this->lockRegistry[$path]['refused']) && empty($this->lockRegistry[$path]['undone'])) {




            $this->cache->invalidateDbCaches($dbname);
        }
    }








    private function lockFile($path, $mode, $dbname)
    {
        $pid = getmypid();
        for ($attempt = 0; ; $attempt++) {
            $kept = $this->keptHandles[$path] ?? null;
            unset($this->keptHandles[$path]);
            if ($kept !== null && $kept['pid'] === $pid) {
                $fp = $kept['fp'];
                try {
                    $this->acquireFlock($fp, $mode, $dbname);
                } catch (\Throwable $e) {
                    fclose($fp);
                    throw $e;
                }
            } else {
                if ($this->writerPriority) {

                    $kept = $this->lockHandles[$path] ?? null;
                    unset($this->lockHandles[$path]);
                }
                if ($kept !== null && $kept['pid'] === $pid) {
                    $fp = $kept['fp'];
                } else {
                    if ($kept !== null) {
                        @fclose($kept['fp']);
                    }

                    if (is_link(dirname($path))) {
                        throw new \RuntimeException("noneDB: the directory of database '{$dbname}' is a symbolic link, not a database (docs/STORAGE_FORMAT.md §3.4)", \noneDB::UNSUPPORTED_FORMAT);
                    }


                    $created = !is_file($path);
                    $fp = is_dir(dirname($path)) ? @fopen($path, 'c+be') : false;
                    if ($fp !== false && $created) {
                        $this->io->setPermissions($path);
                    }
                    if ($fp === false) {
                        clearstatcache(true, dirname($path));
                        if (!is_dir(dirname($path))) {


                            throw new \RuntimeException("noneDB: database '{$dbname}' has no directory", self::DB_GONE);
                        }
                        throw new \RuntimeException("noneDB: cannot open lock file for database '{$dbname}'", \noneDB::LOCK_FAILED);
                    }
                }
                try {
                    if ($this->writerPriority) {
                        $this->acquireGated($fp, $path, $mode, $dbname);
                    } else {
                        $this->acquireFlock($fp, $mode, $dbname);
                    }
                } catch (\Throwable $e) {
                    fclose($fp);
                    throw $e;
                }
            }
            $own = fstat($fp);
            clearstatcache(true, $path);
            $named = @stat($path);
            if ($named !== false && ($own === false || !$own['ino'] || !$named['ino']
                || ($own['ino'] === $named['ino'] && $own['dev'] === $named['dev']))) {
                return $fp;
            }
            flock($fp, LOCK_UN);
            fclose($fp);
            if ($attempt >= 10) {
                throw new \RuntimeException("noneDB: the lock file of database '{$dbname}' keeps being replaced", \noneDB::LOCK_FAILED);
            }
        }
    }







    private function acquireGated($fp, $path, $mode, $dbname)
    {
        $this->metrics['locks']++;
        $until = $this->lockTimeout <= 0 ? INF : min(microtime(true) + $this->lockTimeout, $this->txn['deadline'] ?? INF);
        $gate = $this->turnstile($path, $dbname);
        $this->waitFlock($gate, $mode, $until, $dbname);
        try {
            $this->waitFlock($fp, $mode, $until, $dbname);
        } finally {
            flock($gate, LOCK_UN);
        }
    }





    private function waitFlock($fp, $mode, $until, $dbname)
    {
        if (flock($fp, $mode | LOCK_NB)) {
            return;
        }
        $this->metrics['lockWaits']++;
        $start = microtime(true);
        try {
            while (!flock($fp, $mode | LOCK_NB)) {
                if (microtime(true) >= $until) {
                    $this->metrics['lockTimeouts']++;
                    throw new \RuntimeException("noneDB: timed out after {$this->lockTimeout}s waiting for the lock on database '{$dbname}'", \noneDB::LOCK_FAILED);
                }
                usleep($this->lockRetryDelay);
            }
        } finally {
            $this->metrics['lockWaitSeconds'] += microtime(true) - $start;
        }
    }






    private function turnstile($path, $dbname)
    {
        $kept = $this->turnstiles[$path] ?? null;
        $file = dirname($path, 2) . '/.nonedb-maintenance/turnstile/' . basename(dirname($path), '.ndb4');
        if ($kept !== null) {
            $own = fstat($kept['fp']);
            clearstatcache(true, $file);
            $named = @stat($file);
            if ($kept['pid'] === getmypid() && $named !== false && ($own === false || !$own['ino'] || !$named['ino']
                || ($own['ino'] === $named['ino'] && $own['dev'] === $named['dev']))) {
                return $kept['fp'];
            }
            @fclose($kept['fp']);
            unset($this->turnstiles[$path]);
        }
        $fp = $this->openTurnstile($file);
        if ($fp === false) {
            throw new \RuntimeException("noneDB: cannot open the turnstile of database '{$dbname}' ({$file})", \noneDB::LOCK_FAILED);
        }
        $this->turnstiles[$path] = ['fp' => $fp, 'pid' => getmypid()];
        if (count($this->turnstiles) > self::LOCK_HANDLE_LIMIT) {
            reset($this->turnstiles);
            $oldest = key($this->turnstiles);
            @fclose($this->turnstiles[$oldest]['fp']);
            unset($this->turnstiles[$oldest]);
        }
        return $fp;
    }





    private function openTurnstile($file)
    {
        if (!is_dir(dirname($file)) && !$this->io->makeDirectory(dirname($file), false)) {
            return false;
        }
        $created = !is_file($file);
        $fp = @fopen($file, 'c+be');
        if ($fp !== false && $created) {
            $this->io->setPermissions($file);
        }
        return $fp;
    }





    public function closeKeptHandle($path)
    {
        if (isset($this->lockHandles[$path])) {
            fclose($this->lockHandles[$path]['fp']);
            unset($this->lockHandles[$path]);
        }
    }




    private function keepLockHandle($path, $fp)
    {
        $this->lockHandles[$path] = ['fp' => $fp, 'pid' => getmypid()];
        if (count($this->lockHandles) > self::LOCK_HANDLE_LIMIT) {
            reset($this->lockHandles);
            $oldest = key($this->lockHandles);
            @fclose($this->lockHandles[$oldest]['fp']);
            unset($this->lockHandles[$oldest]);
        }
    }





    private static function parseLockState($raw)
    {
        $tokens = explode(' ', trim($raw, " \0"));
        $state = (string)array_shift($tokens);
        $flags = [];
        $damaged = false;
        if ($state === '') {
            $tokens = [];
        } elseif (preg_match('/^[0-9]{1,18}:[0-9a-f]{8}$/', $state) !== 1) {
            $damaged = true;
        }
        foreach ($tokens as $token) {
            if ($token === 'b' || $token === 'c' || $token === 'd' || $token === 'm') {
                $flags[$token] = true;
            } elseif ($token === 'J') {
                $flags['j']['*'] = true;
            } elseif (strncmp($token, 'j=', 2) === 0 && preg_match('/^j=(main|s[0-9]{1,9})(,(main|s[0-9]{1,9}))*$/', $token) === 1) {
                foreach (explode(',', substr($token, 2)) as $segment) {
                    $flags['j'][$segment] = true;
                }
            } elseif (preg_match('/^g=([0-9]{1,9})>([0-9]{1,9})$/', $token, $m) === 1) {
                $flags['g'] = [(int)$m[1], (int)$m[2]];
            } else {
                $damaged = true;
            }
        }
        if ($damaged) {


            $state = 'damaged';
            $flags = ['j' => ['*' => true], 'damaged' => true];
        }
        return [$state, $flags, $damaged];
    }





    private function loadLockState($dbname, $path)
    {
        $fp = $this->lockRegistry[$path]['fp'];
        fseek($fp, 0);
        $raw = (string)fread($fp, self::LOCK_STATE_SIZE);

        $parsed = $this->parsedLockStates[$path] ?? null;
        if ($parsed !== null && $parsed[0] === $raw) {
            [, $state, $flags, $damaged] = $parsed;
        } else {
            [$state, $flags, $damaged] = self::parseLockState($raw);
            if ($parsed === null && count($this->parsedLockStates) >= 4096) {
                $this->parsedLockStates = [];
            }
            $this->parsedLockStates[$path] = [$raw, $state, $flags, $damaged];
        }


        $seen = $this->generations[$path] ?? null;
        $epoch = false;
        if ($seen !== $state) {
            $colon = strpos($state, ':');
            $epoch = $colon === false ? null : substr($state, $colon + 1);
            $seenEpoch = $seen === null || strpos($seen, ':') === false ? null : substr($seen, strpos($seen, ':') + 1);
            if ($seen === null || $epoch === null || $seenEpoch !== $epoch) {




                if ($this->ownCaches === true || array_key_exists($path, $this->generations) || $this->unlockedLooks === false || isset($this->unlockedLooks[$path])) {
                    $this->cache->invalidateDbCaches($dbname);
                    if ($this->unlockedLooks !== false) {
                        unset($this->unlockedLooks[$path]);
                    }
                }
                $this->layout->forgetDatabaseLayout($dbname);

                unset($this->storeState[$this->dbDir]);
                if ($seen !== null && $this->maintenanceDepth === 0) {
                    $this->checkStoreAfterEpochChange();
                }
            } else {
                $this->cache->refreshDbCaches($dbname);
            }
            $this->generations[$path] = $epoch === null ? null : $state;
        }
        $this->lockRegistry[$path]['gen'] = $damaged ? 0 : (int)$state;
        $this->lockRegistry[$path]['state'] = $state;
        $this->lockRegistry[$path]['epoch'] = $epoch;
        $this->lockRegistry[$path]['flags'] = $flags;
        if ($this->durable) {


            $current = $this->registryEpoch($path);
            $this->lockRegistry[$path]['synced'] = $current === null ? [] : ['e' . $current => true];
        }
    }
























    private function joinSession($dbname, $path, $exclusive, callable $fn, $op)
    {
        $state = $this->lockRegistry[$path]['state'];
        $seen = $this->generations[$path] ?? null;
        if ($seen !== $state) {

            if (strstr((string)$seen, ':') !== strstr($state, ':')) {
                $this->cache->invalidateDbCaches($dbname);
                $this->layout->forgetDatabaseLayout($dbname);
            } else {
                $this->cache->refreshDbCaches($dbname);
            }
            $this->generations[$path] = $state;
        }
        $wrote = $this->lockRegistry[$path]['wrote'];
        $this->lockRegistry[$path]['wrote'] = false;
        $this->lockRegistry[$path]['depth']++;
        try {
            if ($exclusive && $this->lockRegistry[$path]['scope'] === null) {
                return $this->scope->runWriteScope($dbname, $path, $fn, $op);
            }
            if ($op === 'read' && ($this->lockRegistry[$path]['epoch'] === null || !empty($this->lockRegistry[$path]['flags']['b']))) {
                $this->buffer->flushPendingBuffers($dbname);
            }
            return $fn();
        } finally {
            $this->lockRegistry[$path]['depth']--;
            $did = $this->lockRegistry[$path]['wrote'];

            $this->lockRegistry[$path]['wrote'] = $wrote || $did;
            $others = $this->otherHolders($path);
            if ($others !== []) {
                $now = $this->lockRegistry[$path]['state'];
                if ($did) {
                    $epoch = strstr($now, ':') !== strstr($state, ':');
                    foreach ($others as $kernel) {
                        if ($epoch) {
                            $kernel->cache->invalidateDbCaches($dbname);
                            $kernel->layout->forgetDatabaseLayout($dbname);
                        } else {
                            $kernel->cache->refreshDbCaches($dbname);
                        }
                        if (($kernel->generations[$path] ?? null) === $now) {
                            $kernel->generations[$path] = '~' . $now;
                        }
                    }
                }


                if ($this->lockRegistry[$path]['bumped'] && ($this->generations[$path] ?? null) === $now) {
                    $this->generations[$path] = '~' . $now;
                }
            }
        }
    }






    private function otherHolders($path): array
    {
        $holders = [];
        $shared = $this->ownCaches !== true;
        foreach (\noneDB\Internal\Core\Kernel::$instances as $kernel) {
            if ($kernel !== $this->k && array_key_exists($path, $kernel->generations) && (empty($kernel->linked) || !$shared)) {
                $holders[] = $kernel;
                $shared = $shared || !empty($kernel->linked);
            }
        }
        return $holders;
    }





    public function dropElsewhere($dbname, $path): void
    {
        if (!$this->ownCaches) {
            return;
        }
        foreach ($this->otherHolders($path) as $kernel) {
            $kernel->cache->invalidateDbCaches($dbname);
            $kernel->layout->forgetDatabaseLayout($dbname);
        }
    }





    private function checkStoreAfterEpochChange()
    {
        $this->store->checkMaintenanceJournal();
        [, $copy1] = $this->store->readStoreCopy('STORE');
        [, $copy2] = $this->store->readStoreCopy('STORE.2');
        $record = $copy1 ?? $copy2;
        if ($record === null || ($copy1 !== null && $copy2 !== null && $copy1 !== $copy2)) {
            throw new \RuntimeException("noneDB: the store record in {$this->dbDir} is damaged", \noneDB::FORMAT_DAMAGED);
        }
        if (!in_array($this->store->keyCheck(), $record['keys'], true)) {
            throw new \RuntimeException("noneDB: the configured secretKey is not registered for the store in {$this->dbDir}", \noneDB::KEY_NOT_REGISTERED);
        }
        $this->storeState[$this->dbDir][$this->store->keyCheck()] = true;
    }











    public function saveLockState($path, $bump = false, $sync = false, $tail = '')
    {
        if ($bump && !$this->lockRegistry[$path]['bumped']) {
            $this->lockRegistry[$path]['gen']++;
            $this->lockRegistry[$path]['bumped'] = true;
        }
        $this->lockRegistry[$path]['wrote'] = true;
        $epoch = $this->registryEpoch($path);
        if ($epoch === null) {
            $epoch = $this->lockRegistry[$path]['epoch'] = bin2hex(random_bytes(4));
        }
        $gen = max(1, (int)$this->lockRegistry[$path]['gen']);
        $this->lockRegistry[$path]['gen'] = $gen;
        $state = $gen . ':' . $epoch;
        $this->generations[$path] = $state;
        $this->lockRegistry[$path]['state'] = $state;
        $flags = $this->lockRegistry[$path]['flags'];
        unset($this->lockRegistry[$path]['flags']['damaged']);
        foreach (['b', 'c', 'd', 'm'] as $flag) {
            if (!empty($flags[$flag])) {
                $state .= ' ' . $flag;
            }
        }
        if (!empty($flags['g'])) {
            $state .= ' g=' . $flags['g'][0] . '>' . $flags['g'][1];
        }
        if (!empty($flags['j'])) {
            $segments = ' j=' . implode(',', array_keys($flags['j']));
            $state .= (isset($flags['j']['*']) || strlen($state . $segments) > self::LOCK_STATE_SIZE) ? ' J' : $segments;
        }
        $fp = $this->lockRegistry[$path]['fp'];
        $raw = str_pad($state, self::LOCK_STATE_SIZE);
        fseek($fp, 0);
        $written = fwrite($fp, $raw . $tail);
        if ($written !== self::LOCK_STATE_SIZE + strlen($tail) || !fflush($fp)) {
            unset($this->parsedLockStates[$path]);
            throw new \RuntimeException("noneDB: cannot write the lock file of database '" . $this->lockRegistry[$path]['dbname'] . "'");
        }


        if (strpos($state, ' J') === false) {
            unset($flags['damaged']);
            $this->parsedLockStates[$path] = [$raw, $gen . ':' . $epoch, $flags, false];
        } else {
            unset($this->parsedLockStates[$path]);
        }
        if ($this->durable) {

            $tokens = ['e' . $epoch => true];
            foreach (explode(' ', $state) as $i => $token) {
                if ($i > 0) {
                    $tokens[$token] = true;
                }
            }
            $synced = $this->lockRegistry[$path]['synced'] ?? [];
            if (!$sync) {
                foreach ($tokens as $token => $unused) {
                    if (!isset($synced[$token]) && !($token[0] === 'j' && isset($synced['J']))) {
                        $sync = true;
                        break;
                    }
                }
            }
            if ($sync) {
                if (!$this->sync->trySync($fp, $path)) {
                    throw $this->sync->failure('file', $path, false);
                }
                $this->lockRegistry[$path]['synced'] = $tokens;
            }
        }
    }






    public function writeLockArea($path, $offset, $bytes)
    {
        $fp = $this->lockRegistry[$path]['fp'];
        fseek($fp, $offset);
        $written = fwrite($fp, $bytes);
        if ($written !== strlen($bytes) || !fflush($fp)) {
            throw new \RuntimeException("noneDB: cannot write the lock file of database '" . $this->lockRegistry[$path]['dbname'] . "'");
        }
        $this->sync->requireSync($fp, $path);
    }






    public function syncLockState($path)
    {
        unset($this->lockRegistry[$path]['synced']['m']);
        if (!$this->sync->trySync($this->lockRegistry[$path]['fp'], $path)) {
            throw $this->sync->failure('file', $path, true);
        }
    }




    public function setBufferFlag($dbname, $on)
    {
        $path = $this->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path]) || !empty($this->lockRegistry[$path]['flags']['b']) === $on) {
            return;
        }
        if ($on) {
            $this->lockRegistry[$path]['flags']['b'] = true;
        } else {
            unset($this->lockRegistry[$path]['flags']['b']);
        }
        $this->saveLockState($path);
    }






    private function prepareDb($dbname, $path)
    {
        $flags = $this->lockRegistry[$path]['flags'];
        if (!empty($flags['m']) && $this->maintenanceDepth === 0) {
            if (!$this->pendingTransaction($dbname, $path)) {
                throw new \RuntimeException("noneDB: database '{$dbname}' is under maintenance", \noneDB::MAINTENANCE_IN_PROGRESS);
            }
            $flags = $this->lockRegistry[$path]['flags'];
        }
        $quiet = empty($flags['g']) && empty($flags['c']) && empty($flags['d']) && empty($flags['j'])
            && $this->lockRegistry[$path]['epoch'] !== null;
        if ($quiet && isset($this->formatRecords[$path])) {
            return;
        }
        if ($this->lockRegistry[$path]['epoch'] === null && $this->txnJournal->headerOf($path) !== null && $this->layout->restoreTargetState($dbname) !== 'absent') {


            throw new \RuntimeException("noneDB: database '{$dbname}' is damaged: its state record is lost and a transaction is open (docs/STORAGE_FORMAT.md §7.4)", \noneDB::FORMAT_DAMAGED);
        }
        if ($this->noWrites > 0) {

            if (!empty($flags['g'])) {
                throw new \RuntimeException("noneDB: database '{$dbname}' has an interrupted generation switch (recovered by the next write)", \noneDB::FORMAT_DAMAGED);
            }
            $this->layout->resolveDatabaseState($dbname, $path);
            return;
        }
        if ($quiet) {
            $this->layout->resolveDatabaseState($dbname, $path);
            return;
        }
        $this->withLock($dbname, true, function () use ($dbname, $path) {

            if (!empty($this->lockRegistry[$path]['flags']['g'])) {
                $this->layout->recoverGenerationSwitch($dbname, $path);
            }
            $this->layout->resolveDatabaseState($dbname, $path);
            if ($this->lockRegistry[$path]['epoch'] === null) {

                if ($this->layout->dbPresent($dbname)) {
                    $this->lockRegistry[$path]['flags']['j']['*'] = true;


                    if ($this->layout->bufferHoldsFile($this->layout->genDir($dbname))) {
                        $this->lockRegistry[$path]['flags']['b'] = true;
                    }
                }
                $this->saveLockState($path, false, true, $this->txnJournal->headerOf($path) === null ? '' : \noneDB\Internal\Recovery\TxnJournal::closedHeader());


                $this->lockRegistry[$path]['bumped'] = true;
            }
            if (!empty($this->lockRegistry[$path]['flags']['j']) && $this->layout->dbPresent($dbname)) {
                $this->recovery->recoverPendingIndexes($dbname, $path);
            } elseif (!empty($this->lockRegistry[$path]['flags']['j'])) {
                unset($this->lockRegistry[$path]['flags']['j']);
                $this->saveLockState($path);
            }
        }, 'recovery');
    }







    private function pendingTransaction($dbname, $path)
    {
        $state = $this->txnJournal->state($path);
        if ($state === null || $state['state'] !== 'pending') {
            return false;
        }
        if ($this->noWrites === 0) {
            $this->withLock($dbname, true, function () use ($dbname, $path) {
                $this->txnJournal->recover($dbname, $path);
            }, 'recovery');
        }
        return true;
    }







    public function markIndexesPending($dbname, $shardId, $always = false, $reserving = false)
    {
        $path = $this->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path])) {
            return;
        }
        if (!$always && $shardId === null) {
            return;
        }
        if (!$always && isset($this->lockRegistry[$path]['scope']['journal']) && !$this->lockRegistry[$path]['scope']['independent']
            && (!$reserving || $this->scope->noteSegment($dbname, $shardId))) {



            return;
        }
        $segment = \noneDB\Internal\Storage\Layout::segmentName($shardId);
        if (isset($this->lockRegistry[$path]['pending'][$segment])) {
            return;
        }
        $this->lockRegistry[$path]['pending'][$segment] = true;
        $this->lockRegistry[$path]['flags']['j'][$segment] = true;
        $this->saveLockState($path, true);
    }






    public function closePendingIndexes($path)
    {
        unset($this->lockRegistry[$path]['flags']['j']);
        $this->saveLockState($path);
    }





    public function acquireFlock($fp, $mode, $dbname)
    {
        $this->metrics['locks']++;
        if (flock($fp, $mode | LOCK_NB)) {
            return;
        }

        $this->metrics['lockWaits']++;
        $start = microtime(true);
        try {
            if ($this->lockTimeout <= 0) {
                if (!flock($fp, $mode)) {
                    throw new \RuntimeException("noneDB: could not lock database '{$dbname}'", \noneDB::LOCK_FAILED);
                }
                return;
            }

            $until = min($start + $this->lockTimeout, $this->txn['deadline'] ?? INF);
            while (!flock($fp, $mode | LOCK_NB)) {
                if (microtime(true) >= $until) {
                    $this->metrics['lockTimeouts']++;
                    throw new \RuntimeException("noneDB: timed out after {$this->lockTimeout}s waiting for the lock on database '{$dbname}'", \noneDB::LOCK_FAILED);
                }
                usleep($this->lockRetryDelay);
            }
        } finally {
            $this->metrics['lockWaitSeconds'] += microtime(true) - $start;
        }
    }







    public function readWhileHeld(callable $read, string $what)
    {
        $until = microtime(true) + ($this->lockTimeout > 0 ? $this->lockTimeout : 5.0);
        while (($value = $read()) === false) {
            if (microtime(true) >= $until) {
                $this->metrics['lockTimeouts']++;
                throw new \RuntimeException("noneDB: timed out reading {$what}: another process holds it, or it can't be read", \noneDB::LOCK_FAILED);
            }
            usleep($this->lockRetryDelay);
        }
        return $value;
    }










    public function noteWrite($file, $append = false)
    {
        $file = (string)$file;
        unset($this->dataSizes[$file]);
        $owner = null;
        foreach ($this->lockRegistry as $path => $entry) {

            $prefix = substr($path, 0, -4);
            if (strncmp($file, $prefix, strlen($prefix)) === 0) {
                $owner = $path;
                break;
            }
        }
        if ($owner !== null) {
            if (substr($file, -6) === '.jsonl' && strpos($file, '/segments/') !== false) {

                $writes = &$this->segWrites[$owner];
                $writes['seq'] = ($writes['seq'] ?? 0) + 1;
                $writes['paths'][$file] = $writes['seq'];
                unset($writes);
            }
            if ($this->lockRegistry[$owner]['mode'] !== LOCK_EX) {
                throw new \LogicException("noneDB: write to " . basename($file) . " under a shared lock of database '" . $this->lockRegistry[$owner]['dbname'] . "'");
            }
            $this->lockRegistry[$owner]['wrote'] = true;

            if (!$this->lockRegistry[$owner]['bumped']
                && !($append && isset($this->lockRegistry[$owner]['scope']['journal']) && !$this->lockRegistry[$owner]['scope']['independent'])) {
                $this->saveLockState($owner, true);
            }
        } elseif (preg_match('#/[0-9a-f]{32}\.ndb4/#', $file) === 1) {
            throw new \LogicException("noneDB: write to " . basename($file) . " without the lock of its database");
        }
    }




    public function registryEpoch($path)
    {
        $epoch = $this->lockRegistry[$path]['epoch'] ?? null;
        if ($epoch === false) {
            $state = $this->lockRegistry[$path]['state'];
            $epoch = substr($state, strpos($state, ':') + 1);
            $this->lockRegistry[$path]['epoch'] = $epoch;
        }
        return $epoch;
    }












    private function flushPendingGlobals($dbname, $path, $ok = true)
    {
        $pending = $this->lockRegistry[$path]['globals'] ?? [];
        if (empty($pending)) {
            return;
        }
        $this->lockRegistry[$path]['globals'] = [];
        $epoch = $this->registryEpoch($path);
        foreach ($pending as $file => [$kind, $field, $deferredAt]) {
            $global = $kind === 'gfx' ? ($this->fieldIndexCache[$file] ?? null) : ($this->globalSpatialIndexCache[$file] ?? null);
            if (!$ok || !empty($this->lockRegistry[$path]['rolledBack']) || $deferredAt !== $epoch || $global === null) {
                unset($this->fieldIndexCache[$file], $this->globalSpatialIndexCache[$file]);
                continue;
            }
            try {
                if ($kind === 'gfx') {
                    $this->globalFieldIndex->writeGlobalFieldIndex($dbname, $field, $global);
                } else {
                    $this->rtree->writeGlobalSpatialIndex($dbname, $field, $global);
                }
            } catch (\Throwable $e) {
                unset($this->fieldIndexCache[$file], $this->globalSpatialIndexCache[$file]);
                if ($e->getCode() === \noneDB::LOCK_FAILED) {
                    throw $e;
                }

            }
        }
    }

    public function bumpEpoch($dbname)
    {
        $path = $this->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path]) || $this->lockRegistry[$path]['mode'] !== LOCK_EX) {
            throw new \LogicException("noneDB: new epoch of database '{$dbname}' without its exclusive lock");
        }
        $this->flushPendingGlobals($dbname, $path);




        $header = empty($this->lockRegistry[$path]['flags']['m']) ? null : $this->txnJournal->headerOf($path);
        $pending = $header !== null && $header['epoch'] === $this->registryEpoch($path);
        $epoch = $this->lockRegistry[$path]['epoch'] = bin2hex(random_bytes(4));
        $this->saveLockState($path, true, false, $pending ? \noneDB\Internal\Recovery\TxnJournal::headerBytes($header['id'], $epoch, $header['generation']) : '');
        unset($this->globalSkip[$path], $this->segWrites[$path]);




        $prefix = $this->layout->dbHome($dbname);
        foreach ([&$this->dataEpochs, &$this->secondaryChecked, &$this->tailCache] as &$cache) {
            foreach (array_keys($cache) as $key) {
                if (strncmp((string)$key, $prefix, strlen($prefix)) === 0) {
                    unset($cache[$key]);
                }
            }
        }
        unset($cache);
    }





    public function withReadLock($dbname, callable $fn)
    {
        return $this->withLock($dbname, false, $fn, 'read');
    }









    public function bufferFlagged($dbname)
    {
        $entry = $this->lockRegistry[$this->lockPaths[$dbname] ?? ''] ?? null;
        return $entry !== null && ($entry['epoch'] === null || !empty($entry['flags']['b']));
    }



























    public const LOCK_STATE_SIZE = 128;
    public const LOCK_HANDLE_LIMIT = 64;

    public const SNAPSHOT_RETRY = 3303;
    public const DB_GONE = 3399;
    public const DB_ABSENT = 3398;
}
}
namespace noneDB\Internal\Concurrency {

use function array_values, basename, count, dirname, implode, ksort, microtime, realpath, usleep;

use const SORT_STRING;




final class Snapshot
{

    private $k;

    private $rt;

    private $lockRetryDelay;
    private $lockTimeout;
    private $multiLock;
    private $cache;
    private $checkpoints;
    private $layout;
    private $locks;
    private $recovery;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->layout, $this->locks, $this->recovery, $this->segments);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->lockRetryDelay = &$k->lockRetryDelay;
        $this->lockTimeout = &$k->lockTimeout;
        $this->multiLock = &$this->rt->multiLock;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->checkpoints = null;
        $this->layout = null;
        $this->locks = null;
        $this->recovery = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }








    public function withSnapshot(array $dbnames, callable $fn)
    {
        $names = [];
        foreach ($dbnames as $name) {
            $name = $this->layout->normalizeDbName($name);
            $lock = $this->locks->getLockPath($name);
            $dir = realpath(dirname($lock));
            $names[($dir === false ? dirname($lock) : $dir) . '/' . basename($lock)] = $name;
        }
        ksort($names, SORT_STRING);
        $names = array_values($names);
        if (count($names) < 2) {
            return $fn();
        }
        $started = microtime(true);
        while (true) {
            foreach ($names as $name) {

                $this->locks->withReadLock($name, function () use ($name) {
                    $done = false;
                    foreach ($this->segments->listSegments($name) as $segment) {
                        if ($done) {
                            $this->cache->evictBetweenSegments();
                        }
                        $done = true;
                        $this->checkpoints->readJsonlIndex($name, $segment);
                    }
                });
            }
            try {
                return $this->withSharedLocks($names, $fn);
            } catch (\RuntimeException $e) {
                if ($e->getCode() !== \noneDB\Internal\Concurrency\LockManager::SNAPSHOT_RETRY) {
                    throw $e;
                }
                if ($this->lockTimeout > 0 && microtime(true) - $started >= $this->lockTimeout) {
                    throw new \RuntimeException("noneDB: timed out waiting for a consistent snapshot of " . implode(', ', $names), \noneDB::LOCK_FAILED, $e);
                }
                usleep($this->lockRetryDelay);
            }
        }
    }

    private function withSharedLocks(array $names, callable $fn, $i = 0)
    {
        if ($i >= count($names)) {
            $this->multiLock++;
            try {
                return $fn();
            } finally {
                $this->multiLock--;
            }
        }
        return $this->locks->withReadLock($names[$i], function () use ($names, $fn, $i) {
            return $this->withSharedLocks($names, $fn, $i + 1);
        });
    }
}
}
namespace noneDB\Internal\Config {

use function array_key_exists, array_keys, array_reverse, array_unique, basename, ctype_digit, define, defined,
dirname, fclose, file_exists, file_get_contents, flock, floor, getcwd, getenv, implode, in_array, is_array, is_bool,
is_file, is_finite, is_float, is_int, is_link, is_numeric, is_string, json_decode, levenshtein, md5, octdec,
preg_match, preg_replace, realpath, register_shutdown_function, rtrim, spl_object_id, str_replace, strpos,
strtolower, substr, trigger_error, trim;

use const DIRECTORY_SEPARATOR;
use const E_USER_NOTICE, LOCK_UN, NAN, PHP_OS_FAMILY, PHP_SAPI;




final class Configuration
{

    public const SETTINGS = ['secretKey', 'dbDir', 'autoCreateDB', 'shardingEnabled', 'shardSize', 'autoCompactThreshold', 'lockTimeout',
        'lockRetryDelay', 'writerPriority', 'bufferEnabled', 'fieldIndexEnabled', 'spatialIndexEnabled', 'durability', 'cacheMemoryLimit', 'filePermissions',
        'directoryPermissions'];


    private $k;

    private $rt;

    private $autoCreateDB;
    private $bufferEnabled;
    private $cloneSourceId;
    private $dbDir;
    private $devMode;
    private $fieldIndexEnabled;
    private $directoryPermissions;
    private $durable;
    private $filePermissions;
    private $autoCompactThreshold;
    private $keyFingerprint;
    private $lockRetryDelay;
    private $lockTimeout;
    private $shardSize;
    private $shardingEnabled;
    private $spatialIndexEnabled;
    private $writerPriority;
    private $cacheMemoryLimit;
    private $configData;
    private $configFileDir;
    private $configFilePath;
    private $configLoaded;
    private $devModeNoticeShown;
    private $placeholderKeys;
    private $secretKeys;
    private $shutdownCleanupRegistered;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->bufferEnabled = &$k->bufferEnabled;
        $this->cloneSourceId = &$k->cloneSourceId;
        $this->dbDir = &$k->dbDir;
        $this->devMode = &$k->devMode;
        $this->fieldIndexEnabled = &$k->fieldIndexEnabled;
        $this->directoryPermissions = &$k->directoryPermissions;
        $this->durable = &$k->durable;
        $this->filePermissions = &$k->filePermissions;
        $this->autoCompactThreshold = &$k->autoCompactThreshold;
        $this->keyFingerprint = &$k->keyFingerprint;
        $this->lockRetryDelay = &$k->lockRetryDelay;
        $this->lockTimeout = &$k->lockTimeout;
        $this->shardSize = &$k->shardSize;
        $this->shardingEnabled = &$k->shardingEnabled;
        $this->spatialIndexEnabled = &$k->spatialIndexEnabled;
        $this->writerPriority = &$k->writerPriority;
        $this->cacheMemoryLimit = &$rt->cacheMemoryLimit;
        $this->configData = &$rt->configData;
        $this->configFileDir = &$rt->configFileDir;
        $this->configFilePath = &$rt->configFilePath;
        $this->configLoaded = &$rt->configLoaded;
        $this->devModeNoticeShown = &$rt->devModeNoticeShown;
        $this->placeholderKeys = &$rt->placeholderKeys;
        $this->secretKeys = &$rt->secretKeys;
        $this->shutdownCleanupRegistered = &$rt->shutdownCleanupRegistered;
    }




    public function unbind(): void
    {
        $this->k = null;
        $this->rt = null;
    }








    public function initialize($config = null)
    {
        $this->loadConfig($config);
        $this->validateSecretKey();

        if (!$this->shutdownCleanupRegistered) {
            $this->shutdownCleanupRegistered = true;
            register_shutdown_function(static function () {
                self::releaseInterruptedSessions();
            });
        }
    }







    private static function releaseInterruptedSessions()
    {

        if (empty(\noneDB\Internal\Cache\Runtime::get()->lockRegistry) && \noneDB\Internal\Cache\Runtime::get()->txn === null) {
            return;
        }
        foreach (\noneDB\Internal\Cache\Runtime::get()->lockRegistry as $entry) {
            @flock($entry['fp'], LOCK_UN);
            @fclose($entry['fp']);
        }
        \noneDB\Internal\Cache\Runtime::get()->lockRegistry = [];


        \noneDB\Internal\Cache\Runtime::get()->txn = null;
        foreach (\noneDB\Internal\Cache\Runtime::get()->storeLocks as $held) {
            @flock($held['fp'], LOCK_UN);
            @fclose($held['fp']);
        }
        \noneDB\Internal\Cache\Runtime::get()->storeLocks = [];
        \noneDB\Internal\Cache\CacheManager::clearStaticCache();
    }





    public function debugInfo()
    {
        return [
            'dbDir' => $this->dbDir,
            'secretKey' => '***',
            'autoCreateDB' => $this->autoCreateDB,
            'shardingEnabled' => $this->shardingEnabled,
            'shardSize' => $this->shardSize,
            'bufferEnabled' => $this->bufferEnabled,
            'durability' => $this->durable ? 'durable' : 'performance',
            'devMode' => $this->devMode,
        ];
    }

    public function cloned()
    {
        $source = $this->secretKeys[$this->cloneSourceId] ?? null;
        $this->cloneSourceId = spl_object_id($this->k);
        if ($source !== null) {
            $this->secretKeys[$this->cloneSourceId] = $source;
        }
    }

    public function destroyed()
    {

        unset($this->secretKeys[spl_object_id($this->k)]);
    }

    public function getSecretKey()
    {
        return $this->secretKeys[spl_object_id($this->k)] ?? null;
    }

    private function setSecretKey($key)
    {
        $this->secretKeys[spl_object_id($this->k)] = $key;
        $this->cloneSourceId = spl_object_id($this->k);
        $this->keyFingerprint = null;
    }












    private function loadConfig($config = null)
    {
        $arrayConfig = is_array($config) ? $config : [];


        $keyGiven = array_key_exists('secretKey', $arrayConfig);
        $arrayIsComplete = $keyGiven && isset($arrayConfig['dbDir']);


        if (!$this->configLoaded) {
            $this->configData = null;
            $this->configFilePath = null;
            $this->configFileDir = null;

            $configPath = self::findConfigFile();
            if ($configPath !== null) {
                $content = @file_get_contents($configPath);
                if ($content === false) {
                    if (!$arrayIsComplete) {
                        throw new \RuntimeException("noneDB: Cannot read config file: {$configPath}");
                    }
                } else {
                    $data = json_decode($content, true);
                    if (!is_array($data)) {
                        if (!$arrayIsComplete) {
                            throw new \RuntimeException("noneDB: Invalid JSON in config file: {$configPath}");
                        }
                    } else {
                        $this->configData = $data;
                        $this->configFilePath = $configPath;
                        $this->configFileDir = dirname($configPath);
                    }
                }
            }
            $this->configLoaded = true;
        }

        if ($this->configData !== null) {
            self::checkNames($this->configData, self::SETTINGS, 'setting', " in {$this->configFilePath}");
            $fileConfig = $this->configData;
            if (isset($arrayConfig['dbDir'])) {
                unset($fileConfig['dbDir']);
            }
            $this->applyConfig($fileConfig, $this->configFileDir);
        }
        self::checkNames($arrayConfig, self::SETTINGS, 'setting');
        if (!empty($arrayConfig)) {
            $this->applyConfig($arrayConfig, null);
        }
        if ($this->configData !== null || $arrayIsComplete || ($keyGiven && $this->dbDir !== null)) {
            return;
        }

        if (self::isDevModeEnabled()) {
            $this->devMode = true;
            $projectRoot = self::projectRoot();
            if ($this->dbDir === null) {
                $this->dbDir = $projectRoot . '/db/';
            }
            if (!$keyGiven) {

                $this->setSecretKey('nonedb_dev_mode_key_' . md5(__DIR__));
            }
            if (PHP_SAPI !== 'cli' && !$this->devModeNoticeShown) {
                $this->devModeNoticeShown = true;
                trigger_error('noneDB: development mode is active (predictable secretKey). Never use it in production.', E_USER_NOTICE);
            }
            return;
        }

        throw new \RuntimeException(
            "noneDB: Configuration file not found!\n" .
            "Create a '.nonedb' config file in your project root.\n" .
            "See '.nonedb.example' for reference.\n" .
            "For development, set NONEDB_DEV_MODE=true environment variable or define('NONEDB_DEV_MODE', true);"
        );
    }





    private static function configSearchPaths(): array
    {
        $dirs = [self::scriptDir(), __DIR__];
        $root = self::projectRoot();
        if ($root !== __DIR__) {
            $dirs[] = $root;
        }
        $cwd = getcwd();
        if ($cwd !== false) {
            $dirs[] = $cwd;
        }
        $paths = [];
        foreach (array_unique($dirs) as $dir) {
            $paths[] = rtrim($dir, '/\\') . '/' . \noneDB\Internal\Cache\Runtime::get()->configFile;
        }
        return $paths;
    }

    private static function findConfigFile(): ?string
    {
        foreach (self::configSearchPaths() as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        return null;
    }




    private static function scriptDir(): string
    {
        $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
        $dir = null;
        if ($script !== '') {
            $real = realpath($script);
            if ($real !== false) {
                $dir = dirname($real);
            } else {
                $realDir = realpath(dirname($script));
                if ($realDir !== false) {
                    $dir = $realDir;
                }
            }
        }
        if ($dir === null) {
            $cwd = getcwd();
            $dir = $cwd !== false ? $cwd : __DIR__;
        }
        return $dir;
    }




    private static function projectRoot(): string
    {
        $dir = str_replace('\\', '/', __DIR__);
        $pos = strpos($dir, '/vendor/');
        if ($pos !== false) {
            return substr(__DIR__, 0, $pos);
        }
        return __DIR__;
    }

    private static function isDevModeEnabled(): bool
    {
        return getenv('NONEDB_DEV_MODE') === 'true'
            || getenv('NONEDB_DEV_MODE') === '1'
            || (defined('NONEDB_DEV_MODE') && NONEDB_DEV_MODE === true);
    }

    private static function isAbsolutePath(string $path): bool
    {
        return $path !== '' && ($path[0] === '/' || $path[0] === '\\' || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1);
    }






    private function applyConfig(array $config, ?string $baseDir)
    {
        if (array_key_exists('secretKey', $config)) {
            $this->setSecretKey($config['secretKey']);
        }
        if (array_key_exists('dbDir', $config)) {
            if (!is_string($config['dbDir']) || trim($config['dbDir']) === '') {
                throw new \InvalidArgumentException("noneDB: 'dbDir' must be a directory path (a non-empty string)");
            }
            $this->dbDir = $this->resolveDbDir($config['dbDir'], $baseDir);
        }
        if (array_key_exists('autoCreateDB', $config)) {
            $this->autoCreateDB = self::configBool('autoCreateDB', $config['autoCreateDB']);
        }


        if (array_key_exists('shardingEnabled', $config)) {
            $this->shardingEnabled = self::configBool('shardingEnabled', $config['shardingEnabled']);
        }
        if (array_key_exists('shardSize', $config)) {
            $shardSize = self::configNumber($config['shardSize'], true) ?? 0;
            if ($shardSize < 1) {
                throw new \InvalidArgumentException("noneDB: 'shardSize' must be a positive integer");
            }
            $this->shardSize = $shardSize;
        }


        if (array_key_exists('autoCompactThreshold', $config)) {
            $threshold = self::configNumber($config['autoCompactThreshold'], false) ?? 0.0;
            if ($threshold <= 0) {
                throw new \InvalidArgumentException("noneDB: 'autoCompactThreshold' must be greater than 0");
            }
            $this->autoCompactThreshold = $threshold;
        }


        if (array_key_exists('lockTimeout', $config)) {

            $timeout = $config['lockTimeout'];
            if (!is_int($timeout) && !is_float($timeout) && !(is_string($timeout) && is_numeric($timeout))) {
                $timeout = null;
            }
            $timeout = $timeout === null ? NAN : (float)$timeout;
            if (!is_finite($timeout) || $timeout < 0) {
                throw new \InvalidArgumentException("noneDB: 'lockTimeout' must be 0 (wait forever) or a positive number of seconds");
            }
            $this->lockTimeout = $timeout;
        }
        if (array_key_exists('lockRetryDelay', $config)) {
            $delay = self::configNumber($config['lockRetryDelay'], true) ?? 0;
            if ($delay < 1) {
                throw new \InvalidArgumentException("noneDB: 'lockRetryDelay' must be a positive number of microseconds");
            }
            $this->lockRetryDelay = $delay;
        }
        if (array_key_exists('writerPriority', $config)) {
            $this->writerPriority = self::configBool('writerPriority', $config['writerPriority']);
        }


        if (array_key_exists('bufferEnabled', $config)) {
            $this->bufferEnabled = self::configBool('bufferEnabled', $config['bufferEnabled']);
        }


        if (array_key_exists('fieldIndexEnabled', $config)) {
            $this->fieldIndexEnabled = self::configBool('fieldIndexEnabled', $config['fieldIndexEnabled']);
        }
        if (array_key_exists('spatialIndexEnabled', $config)) {
            $this->spatialIndexEnabled = self::configBool('spatialIndexEnabled', $config['spatialIndexEnabled']);
        }
        if (array_key_exists('durability', $config)) {
            $this->durable = self::durabilityMode($config['durability']);
        }
        if (array_key_exists('filePermissions', $config)) {
            $this->filePermissions = self::permissions('filePermissions', $config['filePermissions'], 0600);
        }
        if (array_key_exists('directoryPermissions', $config)) {
            $this->directoryPermissions = self::permissions('directoryPermissions', $config['directoryPermissions'], 0700);
        }
        if (array_key_exists('cacheMemoryLimit', $config)) {
            $limit = $config['cacheMemoryLimit'];
            if ($limit === 'auto') {
                $this->cacheMemoryLimit = null;
            } elseif (!(is_int($limit) && $limit >= 0) && !(is_string($limit) && ctype_digit($limit))) {
                throw new \InvalidArgumentException("noneDB: 'cacheMemoryLimit' must be a non-negative integer (bytes) or 'auto'");
            } else {
                $this->cacheMemoryLimit = (int)$limit;
            }
        }
    }







    public static function durabilityMode($value): bool
    {
        self::durabilityValue($value);
        if ($value === 'durable' && !self::durableSupported()) {
            throw new \RuntimeException("noneDB: durable mode is not supported on " . self::osFamily() . ": "
                . self::platformNote(self::osFamily()) . " Use 'durability' => 'performance' or run on Linux.", \noneDB::UNSUPPORTED_DURABILITY);
        }
        return $value === 'durable';
    }





    public static function durabilityValue($value): void
    {
        if ($value !== 'performance' && $value !== 'durable') {
            throw new \InvalidArgumentException("noneDB: 'durability' must be 'performance' or 'durable'");
        }
    }


    public static function osFamily(): string
    {
        return PHP_OS_FAMILY;
    }


    public static function durableSupported(): bool
    {
        return self::osFamily() === 'Linux';
    }


    public static function platformNote(string $os): string
    {
        switch ($os) {
            case 'Linux':
                return '';
            case 'Darwin':
                return 'fsync() does not flush the drive cache on macOS, and PHP cannot call F_FULLFSYNC.';
            case 'Windows':
                return 'a directory cannot be synced on Windows, so a new file or a rename is not durable.';
        }
        return 'only Linux is supported for durable mode.';
    }






    private static function configNumber($value, bool $integer)
    {
        if (is_string($value) && is_numeric(trim($value))) {
            $value = trim($value) + 0;
        }
        if (is_int($value)) {
            return $integer ? $value : (float)$value;
        }
        if (is_float($value) && is_finite($value) && (!$integer || floor($value) === $value)) {
            return $integer ? (int)$value : $value;
        }
        return null;
    }








    public static function checkNames(array $given, array $known, string $noun, string $where = ''): void
    {
        foreach (array_keys($given) as $name) {
            if (in_array($name, $known, true)) {
                continue;
            }
            $name = (string)$name;
            $closest = null;
            $distance = 3;
            foreach ($known as $candidate) {
                $d = levenshtein(strtolower($name), strtolower($candidate));
                if ($d < $distance) {
                    $closest = $candidate;
                    $distance = $d;
                }
            }
            throw new \InvalidArgumentException("noneDB: unknown {$noun} '{$name}'{$where}" . ($closest === null ? '' : " (did you mean '{$closest}'?)")
                . "; the {$noun}s are: " . implode(', ', $known));
        }
    }





    public static function optionBool(string $name, $value): bool
    {
        if (!is_bool($value)) {
            throw new \InvalidArgumentException("noneDB: '{$name}' must be true or false");
        }
        return $value;
    }






    private static function configBool(string $name, $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === 0) {
            return $value === 1;
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if ($lower === '1' || $lower === 'true') {
                return true;
            }
            if ($lower === '0' || $lower === 'false') {
                return false;
            }
        }
        throw new \InvalidArgumentException("noneDB: '{$name}' must be true or false");
    }






    private static function permissions(string $name, $value, int $owner): int
    {
        $mode = is_int($value) ? $value : (is_string($value) && preg_match('/^0?[0-7]{3}$/D', $value) === 1 ? (int)octdec($value) : -1);
        if ($mode < 0 || $mode > 0777 || ($mode & $owner) !== $owner || ($mode & 0002) !== 0) {
            throw new \InvalidArgumentException("noneDB: '{$name}' must be permission bits like " . ($owner === 0600 ? '0640' : '0750')
                . ' (an integer or an octal string): the owner needs ' . ($owner === 0600 ? 'read and write' : 'read, write and search') . ', the world may not write');
        }
        return $mode;
    }






    private function resolveDbDir(string $dbDir, ?string $baseDir): string
    {
        if (!self::isAbsolutePath($dbDir)) {
            $relative = preg_replace('#^(\./)+#', '', $dbDir);
            $baseDir = $baseDir ?? self::scriptDir();
            $dbDir = rtrim($baseDir, '/\\') . '/' . $relative;
        }
        return rtrim(self::canonicalPath($dbDir), '/\\') . '/';
    }





    public static function canonicalPath(string $path): string
    {
        $missing = [];
        for ($at = rtrim($path, '/\\'); $at !== '' && !file_exists($at) && !is_link($at); $at = dirname($at)) {
            $missing[] = basename($at);
            if (dirname($at) === $at) {
                break;
            }
        }
        $resolved = realpath($at === '' ? DIRECTORY_SEPARATOR : $at);
        $resolved = $resolved === false ? rtrim($at, '/\\') : rtrim($resolved, '/\\');
        foreach (array_reverse($missing) as $part) {
            if ($part === '..') {
                $resolved = dirname($resolved);
            } elseif ($part !== '.' && $part !== '') {
                $resolved .= DIRECTORY_SEPARATOR . $part;
            }
        }
        return $resolved === '' ? DIRECTORY_SEPARATOR : $resolved;
    }





    private function validateSecretKey()
    {
        $key = $this->getSecretKey();
        if (!is_string($key) || trim($key) === '') {
            throw new \InvalidArgumentException(
                "noneDB: 'secretKey' must be a non-empty string. Set it in your .nonedb file or constructor config "
                . "(generate one with: php -r \"echo bin2hex(random_bytes(32));\")."
            );
        }
        if (in_array($key, $this->placeholderKeys, true)) {
            throw new \InvalidArgumentException(
                "noneDB: 'secretKey' is a publicly known key (an example placeholder or a published default key). "
                . "Replace it with a random secret (php -r \"echo bin2hex(random_bytes(32));\"); databases written with it "
                . "move to the new key with noneDB::migrateKey() (docs/CONFIGURATION.md)."
            );
        }
        if ($this->dbDir === null) {
            throw new \RuntimeException("noneDB: 'dbDir' is not configured");
        }
    }





    public static function configExists(): bool
    {
        return self::findConfigFile() !== null;
    }





    public static function getConfigTemplate(): ?string
    {
        $templatePath = __DIR__ . '/.nonedb.example';
        return file_exists($templatePath) ? $templatePath : null;
    }





    public static function clearConfigCache(): void
    {
        \noneDB\Internal\Cache\Runtime::get()->configLoaded = false;
        \noneDB\Internal\Cache\Runtime::get()->configData = null;
        \noneDB\Internal\Cache\Runtime::get()->configFilePath = null;
        \noneDB\Internal\Cache\Runtime::get()->configFileDir = null;
    }





    public static function isDevMode(): bool
    {
        return self::isDevModeEnabled();
    }







    public static function setDevMode(bool $enabled): void
    {
        if ($enabled && !defined('NONEDB_DEV_MODE')) {
            define('NONEDB_DEV_MODE', true);
        }
    }
}
}
namespace noneDB\Internal\Core {

use noneDB\Internal\Config\Configuration;
use noneDB\Internal\Query\Matcher;
use noneDB\Internal\Query\UpdateOps;
use noneDB\Internal\Storage\Segments;

use function array_is_list, array_key_exists, array_key_last, array_keys, array_replace, array_values, count, in_array, is_array, is_callable, is_int,
is_string;

use const JSON_PRESERVE_ZERO_FRACTION;




final class Crud
{

    private $k;

    private $rt;

    private $autoCreateDB;
    private $bufferEnabled;
    private $txn;
    private $buffer;
    private $findFilter;
    private $io;
    private $layout;
    private $locks;
    private $rules;
    private $scope;
    private $segments;
    private $transaction;
    private $writer;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->findFilter, $this->io, $this->layout, $this->locks, $this->rules, $this->scope, $this->segments, $this->transaction, $this->writer);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->bufferEnabled = &$k->bufferEnabled;
        $this->txn = &$this->rt->txn;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->findFilter = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->rules = null;
        $this->scope = null;
        $this->segments = null;
        $this->transaction = null;
        $this->writer = null;
        $this->k = null;
        $this->rt = null;
    }








    public function find($dbname, $filters = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        if ($filters === null || is_int($filters)) {
            $filters = [];
        }
        if (!is_array($filters)) {
            return false;
        }
        return $this->locks->withReadLock($dbname, function () use ($dbname, $filters) {
            return $this->findUnlocked($dbname, $filters);
        });
    }

    public function findUnlocked($dbname, array $filters)
    {
        if (!$this->segments->dbExists($dbname)) {

            return $this->autoCreateDB ? [] : false;
        }
        return array_values($this->findFilter->selectRecords($dbname, $filters));
    }





    private function isRecordList(array $data)
    {
        $i = 0;
        foreach ($data as $k => $v) {
            if ($k !== $i++ || !is_array($v)) {
                return false;
            }
        }
        return true;
    }







    private function validateInsertData($data, bool $keep = false)
    {
        if (!is_array($data)) {
            return [[], "insert data must be array", null];
        }
        if (empty($data)) {
            return [[], "insert data must not be empty", null];
        }
        $keys = array_keys($data);
        $looksLikeList = is_int($keys[0]) && is_array($data[$keys[0]]);
        if (!$looksLikeList) {
            return $this->validItems([$data], $keep);
        }
        if (!$this->isRecordList($data)) {
            return [[], "insert data must be either one record or a list of records", null];
        }
        $items = array_values($data);
        return $this->io->withExactFloats(function () use ($items, $keep) {
            return $this->validItems($items, $keep);
        });
    }




    private function validItems(array $items, bool $keep): array
    {
        $encodings = $keep ? [] : null;
        foreach ($items as $item) {
            if (array_key_exists('key', $item)) {
                return [[], "You cannot set key name to key", null];
            }
            $json = $this->io->encodeJson($item, false, JSON_PRESERVE_ZERO_FRACTION);
            if ($json === false) {
                return [[], "insert data cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value)", null];
            }
            if ($keep) {
                $encodings[] = $json;
            }
        }
        return [$items, null, $encodings];
    }








    public function insert($dbname, $data)
    {
        if ($this->txn !== null && !$this->txn['in']) {

            return $this->transaction->write($dbname, function () use ($dbname, $data) {
                return $this->insert($dbname, $data);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        list($items, $error, $encodings) = $this->validateInsertData($data, $this->bufferEnabled && $this->txn === null);
        if ($error !== null) {
            return array("n" => 0, "error" => $error);
        }
        return $this->refusable($dbname, function () use ($dbname, $items, $encodings) {


            if ($encodings !== null) {
                $ruled = $this->segments->has($dbname, Segments::RULES);
                if (!$ruled || $this->rules->rulesOf($dbname)['unique'] === []) {
                    if ($ruled) {
                        $this->rules->checkWrite($dbname, [], $items, true);
                    }
                    return $this->buffer->insertBuffered($dbname, $encodings);
                }
            }
            if ($this->locks->bufferFlagged($dbname)) {
                $this->buffer->flushPendingBuffers($dbname);
            }
            return $this->writer->insertRecords($dbname, $items);
        }, 'insert');
    }







    public function delete($dbname, $data)
    {
        if ($this->txn !== null && !$this->txn['in']) {
            return $this->transaction->write($dbname, function () use ($dbname, $data) {
                return $this->delete($dbname, $data);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        if (!is_array($data)) {
            return array("n" => 0, "error" => "Please check your delete parameters");
        }
        Matcher::checkFilter($data);
        return $this->locks->withLock($dbname, true, function () use ($dbname, $data) {
            return $this->deleteUnlocked($dbname, $data);
        }, 'delete');
    }

    private function deleteUnlocked($dbname, $data)
    {
        if ($this->locks->bufferFlagged($dbname)) {
            $this->buffer->flushPendingBuffers($dbname);
        }
        if (!$this->segments->dbExists($dbname)) {
            return array("n" => 0);
        }
        $deleted = 0;
        foreach ($this->findFilter->segmentMatches($dbname, $data) as $segment => $records) {
            $deleted += $this->writer->deleteSegmentRecords($dbname, $segment, $records);
        }
        return array("n" => $deleted);
    }










    public function update($dbname, $data, $options = [])
    {
        if ($this->txn !== null && !$this->txn['in']) {
            return $this->transaction->write($dbname, function () use ($dbname, $data, $options) {
                return $this->update($dbname, $data, $options);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        $upsert = $options === [] ? false : $this->upsertOption($options, 'update');
        $error = $this->updateError($data, $upsert, $set);
        if ($error !== null) {
            return array("n" => 0, "error" => $error);
        }
        return $this->refusable($dbname, function () use ($dbname, $data, $upsert, $set) {
            return $this->updateUnlocked($dbname, $data[0], $data[1], $upsert, $set);
        }, 'update');
    }





    public function increment($dbname, $filter, $field, $by, bool $decrement)
    {
        if ($this->txn !== null && !$this->txn['in']) {
            return $this->transaction->write($dbname, function () use ($dbname, $filter, $field, $by, $decrement) {
                return $this->increment($dbname, $filter, $field, $by, $decrement);
            });
        }
        if (!is_array($filter) || (!is_string($field) && !is_int($field))) {
            return array("n" => 0, "error" => "Please check your update parameters");
        }
        return $this->update($dbname, [$filter, ['inc' => [$field => $decrement ? UpdateOps::negated($by) : $by]]]);
    }





    public function upsertOption($options, string $method): bool
    {
        if ($options === []) {
            return false;
        }
        if (!is_array($options)) {
            throw new \InvalidArgumentException("noneDB: the options of {$method}() must be an array");
        }
        Configuration::checkNames($options, ['upsert'], 'option', " of {$method}()");
        return isset($options['upsert']) ? Configuration::optionBool('upsert', $options['upsert']) : false;
    }






    public function updateError($data, bool $upsert, &$set = null)
    {
        $set = null;
        if (!is_array($data) || !array_key_exists(0, $data) || !is_array($data[0]) || !array_key_exists(1, $data)) {
            return "Please check your update parameters";
        }
        $error = UpdateOps::check($data[1], $upsert, $set);
        if ($error === null && $this->io->encodeJson($data[1]) === false) {
            $error = "update data cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value)";
        }
        if ($error === null && $upsert && UpdateOps::filterNamesKey($data[0])) {
            $error = 'upsert filter cannot contain key';
        }
        if ($error === null) {
            Matcher::checkFilter($data[0]);
        }
        return $error;
    }




    public function opsError($ops, bool $upsert)
    {
        $error = UpdateOps::check($ops, $upsert);
        if ($error === null && $this->io->encodeJson($ops) === false) {
            $error = "update data cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value)";
        }
        return $error;
    }




    private function updateUnlocked($dbname, array $filter, array $ops, bool $upsert, $set = false)
    {
        if ($this->locks->bufferFlagged($dbname)) {
            $this->buffer->flushPendingBuffers($dbname);
        }
        $matched = 0;
        if ($this->segments->dbExists($dbname)) {
            foreach ($this->findFilter->segmentMatches($dbname, $filter) as $segment => $records) {
                $matched += count($this->applyOps($dbname, $segment, $records, $ops, $set));
            }
        }
        if ($matched > 0 || !$upsert) {
            return array("n" => $matched);
        }
        return array("n" => 0, "upserted" => $this->insertOne($dbname, UpdateOps::upsertRecord([$filter], $ops)));
    }








    public function applyOps($dbname, $segment, array $records, array $ops, $set = false)
    {
        $after = [];
        $changed = [];
        if ($set === false) {
            $set = UpdateOps::plainSet($ops);
        }
        foreach ($records as $key => $record) {
            if ($set === null) {
                $new = UpdateOps::apply($record, $ops, "record {$key}");
            } else {

                $new = array_replace($record, $set);
                if (array_key_last($new) !== 'key' && array_key_exists('key', $new)) {
                    $own = $new['key'];
                    unset($new['key']);
                    $new['key'] = $own;
                }
            }
            $after[$key] = $new;
            if ($new !== $record) {
                $changed[$key] = $new;
            }
        }
        if (!empty($changed)) {
            $this->writer->updateSegmentRecords($dbname, $segment, $changed, $records);
        }
        return $after;
    }






    public function insertOne($dbname, array $record)
    {
        $result = $this->writer->insertRecords($dbname, [$record]);
        if (isset($result['error'])) {
            throw new WriteRejected($result['error']);
        }
        return $result['keys'][0];
    }









    public function bulkWrite($dbname, $ops)
    {
        if ($this->txn !== null && !$this->txn['in']) {
            return $this->transaction->write($dbname, function () use ($dbname, $ops) {
                return $this->bulkWrite($dbname, $ops);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        $check = 'Please check your bulkWrite parameters';
        if (!is_array($ops) || !array_is_list($ops)) {
            return ['results' => [], 'error' => $check, 'op' => null];
        }
        $entries = [];
        foreach ($ops as $i => $entry) {
            $counts = ['insert' => [2], 'update' => [3, 4], 'delete' => [2]];
            if (!is_array($entry) || !array_is_list($entry) || !is_string($entry[0] ?? null) || !isset($counts[$entry[0]])
                || !in_array(count($entry), $counts[$entry[0]], true)) {
                return ['results' => [], 'error' => $check, 'op' => $i];
            }
            if ($entry[0] === 'insert') {
                [$items, $error] = $this->validateInsertData($entry[1]);
                $entries[] = ['insert', $items];
            } elseif ($entry[0] === 'update') {
                $upsert = $this->upsertOption($entry[3] ?? [], 'bulkWrite');
                $error = $this->updateError([$entry[1], $entry[2]], $upsert, $set);
                $entries[] = ['update', $entry[1], $entry[2], $upsert, $set];
            } else {
                $error = is_array($entry[1]) ? null : 'Please check your delete parameters';
                if ($error === null) {
                    Matcher::checkFilter($entry[1]);
                }
                $entries[] = ['delete', $entry[1]];
            }
            if ($error !== null) {
                return ['results' => [], 'error' => $error, 'op' => $i];
            }
        }
        if (empty($entries)) {
            return ['results' => []];
        }
        $at = null;
        return $this->refusable($dbname, function () use ($dbname, $entries, &$at) {
            if ($this->locks->bufferFlagged($dbname)) {
                $this->buffer->flushPendingBuffers($dbname);
            }
            $results = [];
            foreach ($entries as $at => $entry) {
                if ($entry[0] === 'insert') {
                    $result = $this->writer->insertRecords($dbname, $entry[1]);
                    if (isset($result['error'])) {
                        throw new WriteRejected($result['error']);
                    }
                } elseif ($entry[0] === 'update') {
                    $result = $this->updateUnlocked($dbname, $entry[1], $entry[2], $entry[3], $entry[4]);
                } else {
                    $result = $this->deleteUnlocked($dbname, $entry[1]);
                }
                $results[] = $result;
            }
            return ['results' => $results];
        }, 'bulkWrite', function (string $error) use (&$at) {
            return ['results' => [], 'error' => $error, 'op' => $at];
        });
    }








    public function refusable($dbname, callable $write, string $op, $refused = ['n' => 0])
    {
        try {
            return $this->locks->withLock($dbname, true, $write, $op);
        } catch (WriteRejected $e) {
            if ($this->scope->inWriteScope($dbname)) {
                throw $e;
            }
            if ($refused === null) {
                throw new \RuntimeException('noneDB: ' . $e->getMessage(), \noneDB::WRITE_REJECTED, $e);
            }
            return is_callable($refused) ? $refused($e->getMessage()) : $refused + ['error' => $e->getMessage()];
        }
    }
}
}
namespace noneDB\Internal\Core {

use noneDB\Internal\Cache\Runtime;

use function array_keys, array_values, count, is_array, ksort, microtime;

use const LOCK_SH, SORT_STRING;












final class Transaction
{

    private $k;

    private $rt;

    private $durable;
    private $lockRegistry;
    private $lockTimeout;
    private $txn;
    private $buffer;
    private $layout;
    private $locks;
    private $store;
    private $sync;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->layout, $this->locks, $this->store, $this->sync, $this->txnJournal);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->durable = &$k->durable;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->lockTimeout = &$k->lockTimeout;
        $this->txn = &$rt->txn;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->layout = null;
        $this->locks = null;
        $this->store = null;
        $this->sync = null;
        $this->txnJournal = null;
        $this->k = null;
        $this->rt = null;
    }








    public function run(\noneDB $facade, array $databases, callable $fn)
    {


        $locks = [];
        foreach ($databases as $name) {
            $name = $this->layout->normalizeDbName($name);
            $lock = $this->locks->getLockPath($name);
            if (isset($locks[$lock])) {
                throw new \InvalidArgumentException("noneDB: transaction() names database '{$name}' twice");
            }
            $locks[$lock] = $name;
        }
        if ($locks === []) {
            throw new \InvalidArgumentException('noneDB: transaction() needs the name of at least one database');
        }
        $declared = array_values($locks);
        ksort($locks, SORT_STRING);
        if (!empty($this->lockRegistry)) {
            throw new \LogicException("noneDB: transaction() can't be called inside a transaction, or while the process holds a database lock");
        }


        if (!$this->store->storeExists()) {
            $this->store->openStore(true);
        }
        $this->txn = [
            'id' => \noneDB\Internal\Recovery\TxnJournal::transactionId(array_keys($locks)), 'locks' => $locks, 'dbs' => $declared, 'durable' => $this->durable,

            'state' => 'open',
            'failed' => null,
            'in' => false,
            'writers' => [],
            'ended' => [],
            'syncs' => [], 'pending' => false,

            'deadline' => $this->lockTimeout > 0 ? microtime(true) + $this->lockTimeout : null,
        ];
        $thrown = null;
        $value = null;
        try {

            $value = $this->store->withStoreLock(LOCK_SH, function () use ($facade, $fn) {
                return $this->enter(array_values($this->txn['locks']), 0, $facade, $fn);
            });
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            $txn = $this->txn;
            $this->txn = null;
        }
        if ($txn['ended'] !== [] && count($txn['ended']) === count($txn['writers'])) {
            $this->txnJournal->removeMarker($txn['id']);
        }
        $this->report($txn, $thrown);
        if ($thrown !== null) {
            throw $thrown;
        }
        return $value;
    }





    private function enter(array $names, int $i, \noneDB $facade, callable $fn)
    {
        if ($i === count($names)) {
            try {
                $value = $fn($facade);
            } catch (\Throwable $e) {
                throw $this->txn['failed'] ?? $e;
            }
            if ($this->txn['failed'] !== null) {
                throw $this->txn['failed'];
            }
            if (count($this->txn['writers']) > 1) {


                $this->txnJournal->commitTogether($this->txn['id'], $this->txn['writers']);
            }
            return $value;
        }
        return $this->locks->withLock($names[$i], true, function () use ($names, $i, $facade, $fn) {

            if ($this->locks->bufferFlagged($names[$i])) {
                $this->buffer->flushPendingBuffers($names[$i]);
            }
            return $this->enter($names, $i + 1, $facade, $fn);
        }, 'transaction');
    }





    private function report(array $txn, ?\Throwable $thrown): void
    {
        if ($txn['writers'] === []) {
            return;
        }
        if ($thrown !== null && $thrown->getCode() === \noneDB::OUTCOME_UNKNOWN) {
            $outcome = 'unknown';
        } else {

            $outcome = $thrown === null || $txn['state'] === 'committed' ? 'committed' : 'rolled_back';
        }
        $this->sync->finishOperation('transaction', $txn['dbs'][0], $txn['syncs'], $outcome, $thrown === null ? null : $thrown->getMessage(), ['dbs' => $txn['dbs'], 'pendingRecovery' => $txn['pending']]);
    }










    public function write($dbname, callable $write, bool $answers = true)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        if (!isset($this->txn['locks'][$this->locks->getLockPath($dbname)])) {
            throw self::notNamed($dbname);
        }
        if ($this->durable !== $this->txn['durable']) {
            throw new \LogicException("noneDB: an instance of another durability can't write inside a transaction");
        }
        $this->txn['in'] = true;
        $refused = null;
        try {
            $result = $write();
        } catch (WriteRejected $e) {
            $refused = $e->getMessage();
        } catch (\Throwable $e) {
            $this->txn['failed'] = $this->txn['failed'] ?? $e;
            throw $e;
        } finally {
            $this->txn['in'] = false;
        }
        if ($refused === null && $answers && is_array($result) && isset($result['error'])) {
            $refused = $result['error'];
        }
        if ($refused !== null) {
            $e = new \RuntimeException('noneDB: ' . $refused, \noneDB::WRITE_REJECTED);
            $this->txn['failed'] = $this->txn['failed'] ?? $e;
            throw $e;
        }
        return $result;
    }


    public static function notNamed(string $dbname): \LogicException
    {
        return new \LogicException("noneDB: database '{$dbname}' was not named by the transaction (or belongs to another store)");
    }






    public static function refuse(string $method): void
    {
        if (Runtime::get()->txn !== null) {
            throw new \LogicException("noneDB: {$method}() can't be called inside a transaction");
        }
    }
}
}
namespace noneDB\Internal\Core {

use function array_map, array_slice, bin2hex, count, file_get_contents, filesize, floatval, implode, is_array,
is_bool, is_int, is_link, is_string, max, microtime, min, pow, preg_match, random_bytes, round, scandir, sort,
str_replace, strval;

use const COUNT_RECURSIVE, SORT_STRING;




final class DatabaseOps
{

    private $k;

    private $rt;

    private $autoCreateDB;
    private $dbDir;
    private $indexCache;
    private $verifiedIndexes;
    private $buffer;
    private $cache;
    private $checkpoints;
    private $layout;
    private $locks;
    private $scope;
    private $segments;
    private $shardMeta;
    private $store;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->cache, $this->checkpoints, $this->layout, $this->locks, $this->scope, $this->segments, $this->shardMeta, $this->store);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->dbDir = &$k->dbDir;
        $this->indexCache = &$k->indexCache;
        $this->verifiedIndexes = &$k->verifiedIndexes;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->cache = null;
        $this->checkpoints = null;
        $this->layout = null;
        $this->locks = null;
        $this->scope = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->store = null;
        $this->k = null;
        $this->rt = null;
    }












    public function rebuildIndex($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            return $this->rebuildIndexUnlocked($dbname);
        }, 'rebuildIndex');
    }

    private function rebuildIndexUnlocked($dbname)
    {
        $start = microtime(true);
        $this->buffer->flushPendingBuffers($dbname);
        $segments = $this->segments->listSegments($dbname);
        if (empty($segments)) {
            return ['success' => false, 'error' => 'Database does not exist'];
        }
        $total = 0;
        foreach ($segments as $segment) {
            $total += \noneDB\Internal\Storage\KeyIndex::count($this->checkpoints->rebuildSegmentIndexFromData($dbname, $segment));
            $this->cache->evictBetweenSegments();
        }
        if ($this->segments->isSharded($dbname)) {
            $this->shardMeta->recountMeta($dbname);
        }

        $this->checkpoints->rebuildSecondaryIndexes($dbname, $segments);
        return [
            'success' => true,
            'totalRecords' => $total,
            'time' => round((microtime(true) - $start) * 1000, 2) . 'ms'
        ];
    }






    public function getIndexInfo($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname) {
            return $this->getIndexInfoUnlocked($dbname);
        });
    }

    private function getIndexInfoUnlocked($dbname)
    {
        $segments = $this->segments->listSegments($dbname);
        if (empty($segments)) {
            return null;
        }
        $total = 0;
        $created = null;
        $updated = null;
        foreach ($segments as $segment) {
            $index = $this->checkpoints->readJsonlIndex($dbname, $segment);
            if ($index === null) {
                continue;
            }
            $total += \noneDB\Internal\Storage\KeyIndex::count($index);
            $created = $created === null ? ($index['created'] ?? null) : min($created, $index['created'] ?? $created);
            $updated = max((int)$updated, (int)($index['updated'] ?? 0));
            unset($index);
            $this->cache->evictBetweenSegments();
        }
        $sharded = $this->segments->isSharded($dbname);
        return [
            'exists' => true,
            'version' => 1,
            'created' => $created,
            'updated' => $updated,
            'totalRecords' => $total,
            'sharded' => $sharded,
            'path' => $sharded ? $this->shardMeta->getMetaPath($dbname) : $this->checkpoints->getJsonlIndexPath($dbname, null)
        ];
    }








    public function checkDB($dbname = null)
    {
        if ($dbname === null || $dbname === '' || $dbname === false) {
            return false;
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        if (!$this->autoCreateDB) {

            return $this->locks->withReadLock($dbname, function () use ($dbname) {
                return $this->segments->dbExists($dbname);
            });
        }
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            return $this->segments->dbExists($dbname) || $this->createDBUnlocked($dbname);
        }, 'checkDB');
    }






    public function createDB($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            return $this->createDBUnlocked($dbname);
        }, 'createDB');
    }






    public function createDBUnlocked($dbname)
    {
        if ($this->segments->dbExists($dbname)) {
            return false;
        }
        $this->layout->createDatabaseFiles($dbname);
        $dataPath = $this->segments->getDataPath($dbname);
        $index = $this->checkpoints->newJsonlIndex();
        $index['e'] = bin2hex(random_bytes(4));
        $this->indexCache[\noneDB\Internal\Storage\Checkpoints::ckptPath($dataPath)] = $index;
        $this->verifiedIndexes[\noneDB\Internal\Storage\Checkpoints::ckptPath($dataPath)] = true;
        $this->checkpoints->writeCheckpoint($dbname, null, $index);
        return true;
    }






    public function dropDB($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);

        if (!$this->locks->withLock($dbname, false, function () use ($dbname) {
            return $this->segments->dbExists($dbname);
        })) {
            return ['success' => false, 'files' => 0, 'error' => 'Database does not exist'];
        }
        $result = $this->locks->withLock($dbname, true, function () use ($dbname) {
            if (!$this->segments->dbExists($dbname)) {
                return ['success' => false, 'files' => 0, 'error' => 'Database does not exist'];
            }
            $this->scope->refuseInUncommittedWrite($dbname, 'dropDB');
            $drop = $this->layout->dropDatabaseFiles($dbname, $this->locks->getLockPath($dbname), true);
            if (!$drop['committed']) {
                return ['success' => false, 'files' => 0, 'error' => "Database '{$dbname}' could not be dropped: its files can't be deleted ("
                    . implode(', ', $drop['left']) . ')', 'withdrawn' => true];
            }
            return ['success' => true, 'files' => $drop['removed']];
        }, 'dropDB');
        if (isset($result['withdrawn'])) {


            unset($result['withdrawn']);
            $this->rt->lastOperation['outcome'] = 'rolled_back';
            $this->rt->lastOperation['reason'] = $result['error'];
        }
        return $result;
    }





    private function getDBInfo($dbname)
    {
        return $this->locks->withLock($dbname, false, function () use ($dbname) {
            $format = $this->layout->readFormatRecord($dbname);
            if ($format === null) {
                return false;
            }
            $size = 0;
            foreach ($this->segments->listFilesWithPrefix($this->layout->genDir($dbname) . 'segments/', '/\.jsonl$/') as $file) {
                $size += (int)@filesize($file);
            }
            $info = array("name" => $dbname, "createdTime" => $format['createdAt'], "size" => $this->fileSizeConvert($size));

            $orphans = array_map('basename', $this->segments->listFilesWithPrefix($this->layout->genDir($dbname) . 'segments/', '/\.orphan\.\d+$/'));
            if (!empty($orphans)) {
                $info['orphanFiles'] = $orphans;
            }
            return $info;
        });
    }





    private function fileSizeConvert($bytes)
    {
        $bytes = floatval($bytes);
        $arBytes = array(
            0 => array("UNIT" => "TB", "VALUE" => pow(1024, 4)),
            1 => array("UNIT" => "GB", "VALUE" => pow(1024, 3)),
            2 => array("UNIT" => "MB", "VALUE" => pow(1024, 2)),
            3 => array("UNIT" => "KB", "VALUE" => 1024),
            4 => array("UNIT" => "B", "VALUE" => 1),
        );
        $result = "0 B";
        foreach ($arBytes as $arItem) {
            if ($bytes >= $arItem["VALUE"]) {
                $result = $bytes / $arItem["VALUE"];
                $result = str_replace(".", ",", strval(round($result, 2)))." ".$arItem["UNIT"];
                break;
            }
        }
        return $result;
    }





    public function getDBs($info = false)
    {

        $withMetadata = false;
        $specificDb = null;

        if (is_bool($info)) {
            $withMetadata = $info;
        } else {
            $specificDb = $this->layout->normalizeDbName($info);
        }


        if ($specificDb !== null) {
            return $this->getDBInfo($specificDb);
        }



        $dbs = [];
        if (!$this->store->openStore(false)) {
            return $dbs;
        }
        $names = [];
        foreach (@scandir($this->dbDir) ?: [] as $entry) {
            if (preg_match('/^([0-9a-f]{32})\.ndb4$/', $entry, $m) !== 1 || is_link($this->dbDir . $entry)) {
                continue;
            }
            $format = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($this->dbDir . $entry . '/FORMAT'), 'database');
            $dbname = is_array($format) && is_string($format['name'] ?? null) ? $format['name'] : null;
            if ($dbname === null || preg_match("/^[A-Za-z0-9' -]+$/", $dbname) !== 1 || $this->store->locator($dbname) !== $m[1]) {
                continue;
            }
            $names[] = $dbname;
        }
        sort($names, SORT_STRING);
        foreach ($names as $dbname) {
            if ($withMetadata) {
                $info = $this->getDBInfo($dbname);
                if ($info !== false) {
                    $dbs[] = $info;
                }
            } else {
                $dbs[] = $dbname;
            }
        }
        return $dbs;
    }







    public function limit($array, $limit = 0)
    {
        if (!is_array($array) || !is_int($limit) || $limit <= 0) {
            return false;
        }
        if (empty($array)) {
            return [];
        }

        if (count($array) === count($array, COUNT_RECURSIVE)) {
            return false;
        }
        return array_slice($array, 0, $limit);
    }
}
}
namespace noneDB\Internal\Core {







final class WriteRejected extends \RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct($message, \noneDB::WRITE_REJECTED);
    }
}
}
namespace noneDB\Internal\Diagnostics {

use function array_chunk, array_diff, array_diff_key, array_fill_keys, array_intersect_key, array_keys, array_map, array_merge, array_slice,
array_values, clearstatcache, count, ctype_digit, fclose, fgets, file_exists, file_get_contents, filesize,
fopen, is_array, is_file, is_int, is_string, json_decode, ksort, max, scandir, sort, strlen, substr, time;

use const SORT_NUMERIC;




final class Integrity
{

    private $k;

    private $rt;

    private $integrityChecks;
    private $lastIntegrity;
    private $lockRegistry;
    private $noWrites;
    private $buffer;
    private $cache;
    private $checkpoints;
    private $fieldIndex;
    private $geoJson;
    private $geometry;
    private $globalFieldIndex;
    private $layout;
    private $locks;
    private $records;
    private $recoveryLog;
    private $rtree;
    private $rules;
    private $secondary;
    private $segments;
    private $shardMeta;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->cache, $this->checkpoints, $this->fieldIndex, $this->geoJson, $this->geometry, $this->globalFieldIndex, $this->layout, $this->locks, $this->records, $this->recoveryLog, $this->rtree, $this->rules, $this->secondary, $this->segments, $this->shardMeta, $this->txnJournal);
    }





    public function bind(): void
    {
        $rt = $this->rt;
        $this->integrityChecks = &$rt->integrityChecks;
        $this->lastIntegrity = &$rt->lastIntegrity;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->noWrites = &$rt->noWrites;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->cache = null;
        $this->checkpoints = null;
        $this->fieldIndex = null;
        $this->geoJson = null;
        $this->geometry = null;
        $this->globalFieldIndex = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->recoveryLog = null;
        $this->rtree = null;
        $this->rules = null;
        $this->secondary = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->txnJournal = null;
        $this->k = null;
        $this->rt = null;
    }












    public function checkIntegrity($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        $report = $this->integrityReport($dbname);


        $this->lastIntegrity = ['database' => $dbname, 'ok' => $report['ok'], 'time' => time(), 'records' => $report['records'],
            'issues' => count($report['badLines']) + count($report['tornTail']) + count($report['indexMismatches'])];
        $format = $this->layout->readFormatRecord($dbname);
        if ($format !== null) {
            $this->integrityChecks[$format['databaseId']] = $this->lastIntegrity;
        }
        return $report;
    }




    public function integrityReport($dbname)
    {
        $check = function () use ($dbname) {
            return $this->checkIntegrityLocked($dbname);
        };
        $this->noWrites++;
        try {

            return $this->locks->withLock($dbname, false, $check);
        } finally {
            $this->noWrites--;
        }
    }

    private function checkIntegrityLocked($dbname)
    {
        $report = ['ok' => true, 'database' => $dbname, 'exists' => false, 'segments' => 0, 'lines' => 0, 'records' => 0,
            'badLines' => [], 'tornTail' => [], 'indexMismatches' => [], 'bufferedRecords' => 0, 'pendingRecovery' => false,
            'transaction' => null,
            'quarantineFiles' => [], 'recoveryLog' => [], 'rules' => ['ok' => true, 'file' => 'none', 'violations' => []]];
        $lock = $this->lockRegistry[$this->locks->getLockPath($dbname)] ?? null;
        if ($lock !== null && (!empty($lock['flags']['j']) || !empty($lock['flags']['c']) || !empty($lock['flags']['d'])
            || !empty($lock['flags']['g']) || $lock['epoch'] === null)) {
            $report['pendingRecovery'] = true;
        }
        if ($lock !== null) {


            $report['transaction'] = $this->txnJournal->state($this->locks->getLockPath($dbname));
            $report['pendingRecovery'] = $report['pendingRecovery'] || ($report['transaction']['state'] ?? null) === 'pending';
        }
        if (!$this->layout->dbPresent($dbname)) {
            $report['ok'] = !$report['pendingRecovery'] && $report['transaction'] === null;
            return $report;
        }

        $current = $this->layout->generationNumber($dbname);
        foreach (@scandir($this->layout->dbHome($dbname) . 'generations') ?: [] as $generation) {
            if (ctype_digit((string)$generation) && (int)$generation !== $current) {
                $report['indexMismatches'][] = ['segment' => null, 'index' => 'generation', 'detail' => "generation $generation is not the current one ($current)"];
            }
        }
        $segPrefix = $this->layout->genDir($dbname) . 'segments/s';
        $metaPath = $this->shardMeta->getMetaPath($dbname);
        clearstatcache(true, $metaPath);
        $sharded = file_exists($metaPath);
        $meta = $sharded ? $this->shardMeta->readMeta($dbname) : null;
        if ($sharded && $meta === null) {
            $report['indexMismatches'][] = ['segment' => null, 'index' => 'meta', 'detail' => 'meta file unreadable'];
        }
        $segments = $sharded ? array_map(
            function ($f) use ($segPrefix) {
                return (int)substr($f, strlen($segPrefix));
            },
            $this->segments->listFilesWithPrefix($segPrefix, '/^\d+\.jsonl$/')
        ) : (is_file($this->segments->getDataPath($dbname)) ? [null] : []);
        sort($segments);
        $report['exists'] = !empty($segments) || $sharded;
        $size = $meta !== null ? (int)$meta['shardSize'] : $this->segments->shardSizeOf($dbname);
        if ($sharded && $meta === null) {
            try {
                $size = (int)$this->shardMeta->deriveShardMeta($dbname)['shardSize'];
            } catch (\RuntimeException $e) {
            }
        }
        $manifest = $this->deriveOrReadManifest($dbname);

        $globalFields = [];
        $globalSpatial = [];
        $verified = [];
        foreach ($manifest['fields'] as $field) {
            $global = $this->globalFieldIndex->globalFieldFile($dbname, $field);
            if ($global !== null) {
                $globalFields[$field] = $global;
                $verified[$field] = [];
            }
        }
        foreach ($manifest['spatial'] as $field) {
            $global = $this->rtree->globalSpatialFile($dbname, $field);
            if ($global !== null) {
                $globalSpatial[$field] = $global;
            }
        }
        $liveTotal = 0;
        $maxKey = -1;
        $byShard = [];

        $done = false;
        foreach ($segments as $shardId) {
            if ($done) {
                $this->cache->evictBetweenSegments();
            }
            $done = true;
            $report['segments']++;
            $seg = $shardId === null ? 'main' : $shardId;
            $dataPath = $this->segments->segDataPath($dbname, $shardId);

            $livePos = [];
            $liveLen = [];
            $offset = 0;
            $fp = @fopen($dataPath, 'rb');
            while ($fp !== false && ($line = fgets($fp)) !== false) {
                if (substr($line, -1) !== "\n") {
                    $report['tornTail'][] = ['segment' => $seg, 'offset' => $offset, 'length' => strlen($line)];
                    break;
                }
                $report['lines']++;
                $entry = $this->checkpoints->classifyLine(
                    substr($line, 0, -1),
                    $shardId === null ? 0 : $shardId * $size,
                    $shardId === null ? null : ($shardId + 1) * $size
                );
                if ($entry === null) {
                    $report['badLines'][] = [$seg, $offset, strlen($line)];
                } elseif ($entry[0] === 't') {
                    unset($livePos[$entry[1]], $liveLen[$entry[1]]);
                    $maxKey = max($maxKey, $entry[1]);
                } else {
                    $livePos[$entry[1]] = $offset;
                    $liveLen[$entry[1]] = $entry[3];
                    $maxKey = max($maxKey, $entry[1]);
                }
                $offset += strlen($line);
            }
            if ($fp !== false) {
                fclose($fp);
            }
            ksort($livePos, SORT_NUMERIC);
            $liveTotal += count($livePos);
            $byShard[$shardId === null ? 'main' : $shardId] = count($livePos);




            $kixPath = \noneDB\Internal\Storage\Checkpoints::ckptPath($dataPath);
            clearstatcache(true, $kixPath);
            $raw = is_file($kixPath) && filesize($kixPath) > 0 ? @file_get_contents($kixPath) : null;
            $file = $raw === null ? null : \noneDB\Internal\Storage\KeyIndex::decodeFile($raw);
            clearstatcache(true, $dataPath);
            $fileSize = (int)@filesize($dataPath);
            $index = null;
            if ($raw !== null && $file === null) {
                $report['indexMismatches'][] = ['segment' => $seg, 'index' => 'key', 'detail' => 'not a valid checkpoint (rebuilt on next access)'];
            } elseif ($file !== null) {
                if (!$this->checkpoints->checkpointFits($dataPath, $file[0]['s'], $fileSize, $file[0]['h'] ?? null)) {
                    $report['indexMismatches'][] = ['segment' => $seg, 'index' => 'key', 'detail' => 'checkpoint does not fit the data file (rebuilt on next access)'];
                } else {
                    $index = \noneDB\Internal\Storage\KeyIndex::fromFile($file[0], $file[1]);
                }
            }
            if ($index !== null) {
                $this->checkpoints->replaySegment($dbname, $shardId, $index, $fileSize, null, false);
                [$indexPos, $indexLen] = \noneDB\Internal\Storage\KeyIndex::locate($index, null);
                if ($indexPos != $livePos || $indexLen != $liveLen) {
                    $report['indexMismatches'][] = ['segment' => $seg, 'index' => 'key', 'detail' => count(array_diff_key($livePos, $indexPos)) . ' records not indexed, '
                        . count(array_diff_key($indexPos, $livePos)) . ' indexed records not in the data or elsewhere'];
                }
                $indexPos = $indexLen = null;
            }



            $usedFilters = [];
            $usedBoxes = [];
            $boxedOut = [];
            foreach ($globalFields as $field => $global) {
                $entry = $global['sh'][$shardId] ?? null;
                if ($entry !== null && $this->globalFieldIndex->globalEntryFits($dbname, $shardId, $entry, $global['le'])) {
                    $usedFilters[$field] = (int)$entry['s'];
                }
            }
            foreach ($globalSpatial as $field => $global) {
                $entry = $global['sh'][$shardId] ?? null;
                if ($entry !== null && $this->globalFieldIndex->globalEntryFits($dbname, $shardId, $entry, $global['le'])) {
                    $usedBoxes[$field] = [(int)$entry['s'], $entry['b']];
                }
            }


            $expectedFields = array_fill_keys($manifest['fields'], []);
            $expectedSpatial = array_fill_keys($manifest['spatial'], []);
            foreach (empty($manifest['fields']) && empty($manifest['spatial']) ? [] : array_chunk($livePos, \noneDB\Internal\Storage\RecordIO::BATCH, true) as $chunk) {
                $records = $this->records->readJsonlRecordsBatch($dataPath, $chunk, array_intersect_key($liveLen, $chunk));
                ksort($records, SORT_NUMERIC);
                foreach ($manifest['fields'] as $field) {
                    foreach ($records as $key => $record) {
                        $value = \noneDB\Internal\Query\Values::fieldValue($record, $field, $has);
                        if ($has && $this->fieldIndex->isIndexableValue($value)) {
                            $bucket = \noneDB\Internal\Query\Values::valueKey($value);
                            $held = $expectedFields[$field][$bucket] ?? null;
                            if ($held === null) {
                                $expectedFields[$field][$bucket] = (int)$key;
                            } elseif (is_int($held)) {
                                $expectedFields[$field][$bucket] = [$held, (int)$key];
                            } else {
                                $expectedFields[$field][$bucket][] = (int)$key;
                            }
                        }
                    }
                }
                foreach ($manifest['spatial'] as $field) {
                    foreach ($records as $key => $record) {
                        $geometry = $record[$field] ?? null;
                        $mbr = is_array($geometry) && $this->geoJson->validateGeoJSON($geometry)['valid'] ? $this->geometry->calculateMBR($geometry) : null;
                        if ($mbr !== null) {
                            $expectedSpatial[$field][] = (int)$key;

                            if (isset($usedBoxes[$field]) && !isset($boxedOut[$field]) && $livePos[$key] + $liveLen[$key] + 1 <= $usedBoxes[$field][0]
                                && !$this->rtree->entryBoxHolds($usedBoxes[$field][1], $mbr)) {
                                $boxedOut[$field] = (int)$key;
                            }
                        }
                    }
                }
                $records = null;
            }



            $keyEpoch = is_array($index) && isset($index['e']) && is_string($index['e']) ? $index['e'] : null;
            foreach ($manifest['fields'] as $field) {
                $actual = $this->integrityFieldBuckets($dbname, $shardId, $field, $keyEpoch, $offset);
                if ($actual === null) {
                    continue;
                }
                \noneDB\Internal\Index\FieldIndex::canonicalBuckets($expectedFields[$field]);
                \noneDB\Internal\Index\FieldIndex::canonicalBuckets($actual);
                if ($actual !== $expectedFields[$field]) {
                    $report['indexMismatches'][] = ['segment' => $seg, 'index' => 'field ' . $field, 'detail' => 'buckets differ from the records'];
                }
            }
            foreach ($manifest['spatial'] as $field) {
                $expected = $expectedSpatial[$field];
                $actual = $this->integritySpatialKeys($dbname, $shardId, $field, $keyEpoch, $offset);
                if ($actual === null) {
                    continue;
                }
                sort($actual);
                if ($actual !== $expected) {
                    $report['indexMismatches'][] = ['segment' => $seg, 'index' => 'spatial ' . $field, 'detail' => 'entries differ from the records'];
                }
            }


            foreach ($usedFilters as $field => $bytes) {
                $covered = [];
                foreach ($expectedFields[$field] as $bucket => $keys) {
                    foreach ((array)$keys as $key) {
                        if ($livePos[$key] + $liveLen[$key] + 1 <= $bytes) {
                            $covered[$bucket] = $key;
                            break;
                        }
                    }
                }
                $key = $this->globalFieldIndex->globalFilterLacks($globalFields[$field], $shardId, $covered, $verified[$field]);
                if ($key !== null) {
                    $report['indexMismatches'][] = ['segment' => $seg, 'index' => 'global field ' . $field, 'detail' => "rules the shard out for the value of its record $key"];
                }
            }
            foreach ($boxedOut as $field => $key) {
                $report['indexMismatches'][] = ['segment' => $seg, 'index' => 'global spatial ' . $field, 'detail' => "its box leaves out the geometry of its record $key"];
            }
        }
        $report['records'] = $liveTotal;

        if ($meta !== null) {



            $listed = [];
            $needed = [];
            foreach ($meta['shards'] as $shard) {
                $listed[] = (int)$shard['id'];
                if ((int)$shard['count'] > 0 || (int)$shard['id'] * $size >= (int)$meta['nextKey']) {
                    $needed[] = (int)$shard['id'];
                }
            }
            if (array_diff($segments, $listed) !== [] || array_diff($needed, $segments) !== []) {
                $report['indexMismatches'][] = ['segment' => null, 'index' => 'meta', 'detail' => 'shards listed in the meta differ from the shard files'];
            }
            if ((int)($meta['totalRecords'] ?? -1) !== $liveTotal) {
                $report['indexMismatches'][] = ['segment' => null, 'index' => 'meta', 'detail' => "totalRecords {$meta['totalRecords']}, data has $liveTotal"];
            }
            if ((int)$meta['nextKey'] <= $maxKey) {
                $report['indexMismatches'][] = ['segment' => null, 'index' => 'meta', 'detail' => "nextKey {$meta['nextKey']} would reuse key $maxKey"];
            }
        }

        foreach (array_merge([$this->buffer->getBufferPath($dbname)], $this->buffer->flushingFiles($dbname)) as $buffer) {
            if (is_file($buffer)) {
                $report['bufferedRecords'] += count($this->buffer->readBufferRecords($buffer));
            }
        }
        $report['quarantineFiles'] = array_map('basename', $this->segments->listFilesWithPrefix($this->layout->dbHome($dbname) . 'recovery/q.', '/\.bin$/'));
        $report['recoveryLog'] = array_slice($this->recoveryLog->getRecoveryLogEntries($dbname), -20);
        $report['ok'] = empty($report['badLines']) && empty($report['tornTail']) && empty($report['indexMismatches']) && !$report['pendingRecovery'];
        if ($report['transaction'] !== null) {
            $report['ok'] = false;
        }
        $report['rules'] = $this->rules->integrityReport($dbname);
        if (!$report['rules']['ok']) {

            $report['ok'] = false;
        }
        return $report;
    }




    private function deriveOrReadManifest($dbname)
    {
        $path = $this->fieldIndex->getIndexManifestPath($dbname);
        $content = is_file($path) ? @file_get_contents($path) : false;
        $manifest = $content === false ? [] : json_decode($content, true);
        if (!is_array($manifest) || ($content !== false && ($manifest['kind'] ?? null) !== 'indexes')) {
            $manifest = $this->fieldIndex->deriveIndexManifest($dbname);
        }
        return ['fields' => array_values($manifest['fields'] ?? []), 'spatial' => array_values($manifest['spatial'] ?? [])];
    }





    private function integrityFieldBuckets($dbname, $shardId, $field, $keyEpoch, $complete)
    {
        $file = $this->secondary->readSecondaryFile($this->fieldIndex->getFieldIndexPath($dbname, $field, $shardId));
        if ($file === null || !$this->integrityHeaderFits($dbname, $shardId, $file[0], 'fx', $field, $keyEpoch, $complete)) {
            return null;
        }
        $buckets = $this->fieldIndex->decodeFieldIndexBody($file[0], $file[1]);
        if ($buckets === null) {
            return [];
        }
        $index = $this->fieldIndex->newFieldIndex($field);
        $index['b'] = $buckets;
        $index['s'] = $file[0]['s'];
        $index['e'] = $file[0]['e'];
        $index['mk'] = (int)($file[0]['mk'] ?? -1);
        $this->fieldIndex->replayFieldIndex($dbname, $shardId, $index, $complete);
        return $index['b'];
    }





    private function integritySpatialKeys($dbname, $shardId, $field, $keyEpoch, $complete)
    {
        $file = $this->secondary->readSecondaryFile($this->rtree->getSpatialIndexPath($dbname, $field, $shardId));
        if ($file === null || !$this->integrityHeaderFits($dbname, $shardId, $file[0], 'rx', $field, $keyEpoch, $complete)) {
            return null;
        }
        $tree = $this->rtree->treeOf($field, $file[0], $file[1]);
        if ($tree === null) {
            return [];
        }
        $this->rtree->replaySpatialIndex($dbname, $shardId, $tree, $complete);
        $this->rtree->rtreeMaps($tree);
        return array_keys($tree['leafOf']);
    }

    private function integrityHeaderFits($dbname, $shardId, array $header, $kind, $field, $keyEpoch, $complete)
    {

        $version = $kind === 'fx' ? \noneDB\Internal\Index\FieldIndex::version($field) : 1;
        return ($header['kind'] ?? null) === $kind && ($header['v'] ?? null) === $version && ($header['field'] ?? null) === (string)$field && $keyEpoch !== null
            && ($header['e'] ?? null) === $keyEpoch && is_int($header['s'] ?? null) && $header['s'] >= 0 && $header['s'] <= $complete
            && $this->checkpoints->segmentCrc($this->segments->segDataPath($dbname, $shardId), $header['s']) === ($header['h'] ?? null);
    }
}
}
namespace noneDB\Internal\Diagnostics {

use function array_sum, array_values, count, filesize, in_array, is_dir, is_file, is_link, memory_get_peak_usage,
memory_get_usage, preg_match, scandir, strlen, strncmp, substr;




final class Metrics
{

    private $k;

    private $rt;

    private $integrityChecks;
    private $lastIntegrity;
    private $lockRegistry;
    private $metrics;
    private $noWrites;
    private $buffer;
    private $fieldIndex;
    private $layout;
    private $locks;
    private $rules;
    private $shardInfo;
    private $sync;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->fieldIndex, $this->layout, $this->locks, $this->rules, $this->shardInfo, $this->sync);
    }





    public function bind(): void
    {
        $rt = $this->rt;
        $this->integrityChecks = &$rt->integrityChecks;
        $this->lastIntegrity = &$rt->lastIntegrity;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->metrics = &$rt->metrics;
        $this->noWrites = &$rt->noWrites;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->fieldIndex = null;
        $this->layout = null;
        $this->locks = null;
        $this->rules = null;
        $this->shardInfo = null;
        $this->sync = null;
        $this->k = null;
        $this->rt = null;
    }




    public function getMetrics($dbname)
    {
        $metrics = ['process' => $this->processMetrics()];
        if ($dbname !== null) {
            $metrics['database'] = $this->databaseMetrics($this->layout->normalizeDbName($dbname));
        }
        return $metrics;
    }

    private function processMetrics()
    {
        $m = $this->metrics;
        $durability = $this->sync->getDurability();
        return [
            'indexCache' => ['hits' => $m['hits'], 'misses' => $m['misses'], 'evictions' => $m['evictions'],
                'limit' => \noneDB\Internal\Cache\CacheManager::cacheLimitBytes()],
            'indexReads' => ['pages' => $m['pages'], 'bytes' => $m['bytes']],
            'checkpoints' => ['written' => $m['checkpoints'], 'seconds' => $m['checkpointSeconds']],
            'compactions' => ['count' => $m['compactions'], 'seconds' => $m['compactionSeconds']],
            'locks' => ['acquired' => $m['locks'], 'waited' => $m['lockWaits'], 'waitSeconds' => $m['lockWaitSeconds'], 'timeouts' => $m['lockTimeouts']],
            'recovery' => ['events' => $m['recoveryEvents'], 'actions' => $m['recoveryActions']],
            'durability' => ['mode' => $durability['mode'], 'lastOperation' => $durability['lastOperation'],
                'lastSyncError' => $durability['lastSyncError'], 'syncs' => $durability['syncs']],
            'integrity' => $this->lastIntegrity,
            'memory' => ['usage' => memory_get_usage(), 'peak' => memory_get_peak_usage()],
        ];
    }




    private function databaseMetrics($dbname)
    {
        $this->noWrites++;
        try {
            return $this->locks->withLock($dbname, false, function () use ($dbname) {
                if (!$this->layout->dbPresent($dbname)) {
                    return ['name' => $dbname, 'exists' => false];
                }
                $info = $this->shardInfo->getShardInfoUnlocked($dbname);
                $flags = $this->lockRegistry[$this->locks->getLockPath($dbname)]['flags'];
                $buffered = $this->buffer->getBufferRecordCount($this->buffer->getBufferPath($dbname));
                foreach ($this->buffer->flushingFiles($dbname) as $file) {
                    $buffered += count($this->buffer->readBufferRecords($file));
                }
                $manifest = $this->fieldIndex->getIndexManifest($dbname);
                $databaseId = $this->layout->readFormatRecord($dbname)['databaseId'];
                return [
                    'name' => $dbname,
                    'exists' => true,
                    'databaseId' => $databaseId,
                    'generation' => $this->layout->generationNumber($dbname),
                    'layout' => $info['sharded'] ? 'sharded' : 'single',
                    'shardSize' => $info['shardSize'],
                    'segments' => $info['sharded'] ? $info['shards'] : 1,
                    'records' => $info['totalRecords'],
                    'nextKey' => $info['nextKey'],
                    'bufferedRecords' => $buffered,
                    'fieldIndexes' => array_values($manifest['fields']),
                    'spatialIndexes' => array_values($manifest['spatial']),
                    'rules' => $this->rules->fileState($dbname),
                    'bytes' => $this->databaseBytes($dbname),
                    'state' => ['buffered' => !empty($flags['b']),

                        'recoveryPending' => !empty($flags['j']) || !empty($flags['c']) || !empty($flags['d']) || !empty($flags['g']) || !empty($flags['m'])],
                    'integrity' => $this->integrityChecks[$databaseId] ?? null,
                ];
            });
        } finally {
            $this->noWrites--;
        }
    }




    private function databaseBytes($dbname)
    {
        $home = $this->layout->dbHome($dbname);
        $active = 'generations/' . $this->layout->generationNumber($dbname) . '/';
        $bytes = ['data' => 0, 'indexes' => 0, 'buffer' => 0, 'metadata' => 0, 'recovery' => 0, 'other' => 0];
        $walk = function ($dir, $prefix) use (&$walk, &$bytes, $active) {
            foreach (@scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || is_link($dir . $entry)) {
                    continue;
                }
                if (is_dir($dir . $entry)) {
                    $walk($dir . $entry . '/', $prefix . $entry . '/');
                    continue;
                }
                if (!is_file($dir . $entry)) {
                    continue;
                }
                $file = $prefix . $entry;
                $inActive = strncmp($file, $active, strlen($active)) === 0;
                $relative = $inActive ? substr($file, strlen($active)) : null;
                if ($inActive && preg_match('#^segments/[^/]+\.jsonl$#', $relative) === 1) {
                    $class = 'data';
                } elseif ($inActive && preg_match('#^(?:segments/[^/]+\.kix|indexes/[^/]+\.(?:fx|gfx)|spatial/[^/]+\.(?:rx|grx))$#', $relative) === 1) {
                    $class = 'indexes';
                } elseif ($inActive && strncmp($relative, 'buffer/', 7) === 0) {
                    $class = 'buffer';
                } elseif (in_array($inActive ? $relative : $file, $inActive ? ['metadata', 'shards.json', 'indexes.json', 'rules', 'ttl.next'] : ['FORMAT', 'CURRENT', 'LOCK'], true)) {
                    $class = 'metadata';
                } elseif (strncmp($file, 'recovery/', 9) === 0) {
                    $class = 'recovery';
                } else {
                    $class = 'other';
                }
                $bytes[$class] += (int)@filesize($dir . $entry);
            }
        };
        $walk($home, '');
        $walk = null;
        $bytes['total'] = array_sum($bytes);
        return $bytes;
    }
}
}
namespace noneDB\Internal\Durability {

use function array_reverse, basename, bin2hex, chmod, clearstatcache, dirname, fclose, fflush, file_exists,
file_put_contents, fopen, fseek, ftell, ftruncate, fwrite, ini_get, ini_set, is_dir, is_link, is_string,
json_encode, json_last_error_msg, mkdir, random_bytes, rmdir, rtrim, strlen,
microtime, substr, touch, unlink;

use const JSON_PRESERVE_ZERO_FRACTION, JSON_PRETTY_PRINT, JSON_THROW_ON_ERROR,
JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, SEEK_END;




final class FileIO
{

    private $k;

    private $rt;

    private $appendMismatch;
    private $directoryPermissions;
    private $durable;
    private $exactFloats;
    private $filePermissions;
    private $metrics;
    private $checkpoints;
    private $locks;
    private $recovery;
    private $scope;
    private $sync;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->checkpoints, $this->locks, $this->recovery, $this->scope, $this->sync);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->appendMismatch = &$k->appendMismatch;
        $this->directoryPermissions = &$k->directoryPermissions;
        $this->durable = &$k->durable;
        $this->filePermissions = &$k->filePermissions;
        $this->exactFloats = &$rt->exactFloats;
        $this->metrics = &$rt->metrics;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->checkpoints = null;
        $this->locks = null;
        $this->recovery = null;
        $this->scope = null;
        $this->sync = null;
        $this->k = null;
        $this->rt = null;
    }









    public function encodeHeader(array $header)
    {
        $json = $this->encodeJson($header);
        return $json === false ? false : \noneDB\Internal\Storage\KeyIndex::sealHeader($json);
    }





    public function encodeJson($data, $prettyPrint = false, $extraFlags = 0)
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | $extraFlags;
        if ($prettyPrint) {
            $flags |= JSON_PRETTY_PRINT;
        }



        if ($this->exactFloats || ini_get('serialize_precision') === '-1') {
            try {
                return json_encode($data, $flags | JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                return false;
            }
        }
        return $this->withExactFloats(function () use ($data, $flags) {
            try {
                return json_encode($data, $flags | JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                return false;
            }
        });
    }




    public function withExactFloats(callable $fn)
    {
        $precision = ini_get('serialize_precision');
        if ($precision !== '-1') {
            ini_set('serialize_precision', '-1');
        }
        $this->exactFloats = true;
        try {
            return $fn();
        } finally {
            $this->exactFloats = false;
            if ($precision !== '-1') {
                ini_set('serialize_precision', (string)$precision);
            }
        }
    }





    public function encodeRecord(array $record)
    {

        $json = $this->encodeJson($record, false, JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            throw new \InvalidArgumentException('noneDB: record cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value): ' . json_last_error_msg());
        }
        return $json;
    }
















    public function writeFileAtomic($path, $content, $mode = 'derived', $note = true)
    {
        $started = microtime(true);
        $mode = $mode === true ? 'replace' : ($mode === false ? 'derived' : $mode);
        if ($mode === 'replace') {
            $this->scope->refuseUncommittedFile($path, 'replacement');
        }
        if ($note) {
            $this->locks->noteWrite($path);
        }
        $required = $this->durable && $mode !== 'derived';
        $sync = $required || $mode === 'replace';
        $dir = dirname($path);
        if (!is_dir($dir) && !$this->makeDirectory($dir)) {
            return false;
        }
        $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
        if (!$sync && is_string($content)) {
            $written = @file_put_contents($tmp, $content);
            if ($written === false || $written !== strlen($content)) {
                @unlink($tmp);
                return false;
            }
            $this->setPermissions($tmp);
        } else {
            $fp = @fopen($tmp, 'xb');
            if ($fp === false) {
                return false;
            }
            try {
                $ok = true;
                foreach (is_string($content) ? [$content] : $content as $chunk) {
                    if (!$this->writeAll($fp, $chunk, $path)) {
                        $ok = false;
                        break;
                    }
                }
            } catch (\Throwable $e) {
                fclose($fp);
                @unlink($tmp);
                throw $e;
            }
            $ok = $ok && fflush($fp);
            $synced = $ok && $sync ? $this->sync->syncHandle($fp, $path) : null;
            fclose($fp);
            if (!$ok) {
                @unlink($tmp);
                return false;
            }
            if ($required) {
                $this->sync->noteRequired('file', $synced === true);
            }
            if ($sync && $synced !== true) {
                @unlink($tmp);
                throw $this->sync->failure('file', $path, false);
            }
            $this->setPermissions($tmp);
        }
        if (!$this->sync->renameWithRetry($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        clearstatcache(true, $path);
        if ($sync) {
            $dirSynced = $this->sync->syncDirectory($dir) === true;
            if ($required) {
                $this->sync->noteRequired('dir', $dirSynced);
                if (!$dirSynced) {
                    throw $this->sync->failure('dir', $dir, true);
                }
            }
        }
        if ($mode === 'derived') {

            $this->metrics['checkpoints']++;
            $this->metrics['checkpointSeconds'] += microtime(true) - $started;
        }
        return true;
    }





    public function writeDerivedFile($path, $content)
    {


        $this->scope->noteDerivedFile($path);
        return $this->writeFileAtomic($path, $content, 'derived', false);
    }





    public function writeAll($fp, $bytes, $path)
    {
        for ($done = 0, $length = strlen($bytes); $done < $length; $done += $n) {
            $chunk = $done === 0 ? $bytes : substr($bytes, $done);
            $n = fwrite($fp, $chunk);
            if ($n === false || $n <= 0) {
                return false;
            }
        }
        return true;
    }







    public function makeDirectory($dir, bool $sync = true)
    {
        $dir = rtrim($dir, '/');
        $missing = [];
        for ($at = $dir; $at !== '' && $at !== '.' && $at !== '/' && !is_dir($at); $at = dirname($at)) {
            $missing[] = $at;
        }
        foreach (array_reverse($missing) as $new) {
            if (!@mkdir($new, $this->directoryPermissions) && !is_dir($new)) {
                return false;
            }
            $this->setPermissions($new, true);
            if ($sync) {
                $this->sync->requireSync(null, dirname($new), 'dir');
            }
        }
        return true;
    }





    public function setPermissions($path, $directory = false)
    {
        @chmod($path, $directory ? $this->directoryPermissions : $this->filePermissions);
    }







    public function fsUnlink($path)
    {
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return false;
        }
        $this->scope->refuseUncommittedFile($path, 'removal');
        $this->locks->noteWrite($path);
        $ok = @unlink($path);
        clearstatcache(true, $path);
        return $ok;
    }

    public function fsRename($from, $to)
    {
        $this->scope->refuseUncommittedFile($from, 'rename');
        $this->scope->refuseUncommittedFile($to, 'replacement');
        $this->locks->noteWrite($from);
        $this->locks->noteWrite($to);
        $ok = $this->sync->renameWithRetry($from, $to);
        clearstatcache(true, $from);
        clearstatcache(true, $to);
        return $ok;
    }

    public function fsTouch($path)
    {
        $this->locks->noteWrite($path);
        $created = !file_exists($path);
        $ok = @touch($path);
        if ($ok && $created) {
            $this->setPermissions($path);
        }
        clearstatcache(true, $path);
        return $ok;
    }


    public function fsMkdir($path)
    {
        $path = rtrim($path, '/');
        clearstatcache(true, $path);
        if (is_dir($path)) {
            return true;
        }
        $this->locks->noteWrite($path . '/');
        return $this->makeDirectory($path);
    }


    public function fsRmdir($path)
    {
        $path = rtrim($path, '/');
        clearstatcache(true, $path);
        if (!is_dir($path)) {
            return false;
        }
        $this->locks->noteWrite($path . '/');
        return @rmdir($path);
    }


    public function fsTruncate($path, $size)
    {
        $this->locks->noteWrite($path);
        $fp = @fopen($path, 'r+b');
        if ($fp === false) {
            return false;
        }
        $ok = ftruncate($fp, $size);
        fclose($fp);
        clearstatcache(true, $path);
        return $ok;
    }













    public function appendToFile($path, $bytes, $dbname = null, $expected = null, $segment = null)
    {
        $this->locks->noteWrite($path, $dbname !== null);
        $this->appendMismatch = false;
        $fp = @fopen($path, 'c+b');
        if ($fp === false) {

            $dir = dirname($path);
            if (is_dir($dir) || !$this->makeDirectory($dir) || ($fp = @fopen($path, 'c+b')) === false) {
                return false;
            }
        }
        try {
            if (fseek($fp, 0, SEEK_END) !== 0) {
                return false;
            }
            $offset = ftell($fp);
            if ($offset === false) {
                return false;
            }
            if ($offset === 0) {
                $this->setPermissions($path);
            }
            if ($expected !== null && $offset !== (int)$expected) {



                if ($dbname === null || $offset < (int)$expected || $this->checkpoints->lastNewlineIn($path, (int)$expected, $offset) >= 0) {
                    $this->appendMismatch = true;
                    return false;
                }
                $this->recovery->quarantineAndCut($dbname, $segment, $path, (int)$expected, $offset);
                fseek($fp, 0, SEEK_END);
                $offset = ftell($fp);
                if ($offset !== (int)$expected) {
                    $this->appendMismatch = true;
                    return false;
                }
            }
            if ($dbname !== null) {

                $this->scope->markScopeFile($dbname, $path, $offset, $fp);
            }

            if (!$this->writeAll($fp, $bytes, $path) || !fflush($fp)) {

                $this->undoAppend($fp, $offset, $path, null, $dbname !== null && $this->scope->journalOpen($dbname));
                return false;
            }
            if ($dbname !== null) {

                if ($this->durable && !$this->scope->journalOpen($dbname)) {
                    if (!$this->sync->trySync($fp, $path)) {
                        $this->undoAppend($fp, $offset, $path, $this->sync->failure('file', $path, false));
                    }
                    if ($offset === 0 && !$this->sync->trySync(null, dirname($path), 'dir')) {
                        $this->undoAppend($fp, $offset, $path, $this->sync->failure('dir', dirname($path), false));
                    }
                }
            }
            return $offset;
        } finally {
            fclose($fp);
            clearstatcache(true, $path);
        }
    }









    private function undoAppend($fp, $offset, $path, ?\RuntimeException $cause, $journaled = false)
    {
        try {
            $ok = ftruncate($fp, $offset) && $this->sync->syncUndo($fp, $path);
        } catch (\Throwable $e) {
            $ok = false;
        }
        if (!$ok && !$journaled) {
            throw new \RuntimeException("noneDB: an append to " . basename($path) . " failed and could not be cut back: the outcome is unknown, read the state again", \noneDB::OUTCOME_UNKNOWN, $cause);
        }
        if ($cause !== null) {
            throw $cause;
        }
    }









    public function atomicWrite($path, $data, $prettyPrint = false, $mode = 'derived')
    {
        $json = $this->encodeJson($data, $prettyPrint);
        if ($json === false) {
            return false;
        }
        return $this->writeFileAtomic($path, $json, $mode);
    }
}
}
namespace noneDB\Internal\Durability {

use function basename, clearstatcache, fclose,
file_exists, fopen, fsync, microtime, rename, rtrim, stream_get_meta_data, strlen, strncmp, substr,
time, usleep;

use const LOCK_EX, PHP_OS_FAMILY;




final class Sync
{

    private $k;

    private $rt;

    private $dbDir;
    private $durable;
    private $lockTimeout;
    private $lastOperation;
    private $lastSyncError;
    private $lockRegistry;
    private $syncStats;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->dbDir = &$k->dbDir;
        $this->durable = &$k->durable;
        $this->lockTimeout = &$k->lockTimeout;
        $this->lastOperation = &$rt->lastOperation;
        $this->lastSyncError = &$rt->lastSyncError;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->syncStats = &$rt->syncStats;
    }




    public function unbind(): void
    {
        $this->k = null;
        $this->rt = null;
    }







    public function syncHandle($fp, $path = null)
    {
        $meta = @stream_get_meta_data($fp);
        if (($meta['wrapper_type'] ?? '') !== 'plainfile') {
            return null;
        }
        $ok = @fsync($fp);
        $this->countSync('file', $ok, $path);
        return $ok;
    }






    public function syncDirectory($dir)
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return null;
        }
        $dir = rtrim($dir, '/\\');
        $fp = @fopen($dir . '/', 'r');
        if ($fp === false) {
            $this->countSync('dir', false, $dir);
            return false;
        }
        try {
            $ok = @fsync($fp);
            $this->countSync('dir', $ok, $dir);
            return $ok;
        } finally {
            fclose($fp);
        }
    }

    private function countSync($kind, $ok, $path)
    {
        $this->syncStats[$kind]++;
        if (!$ok) {
            $this->syncStats['failed']++;
            $this->lastSyncError = ['path' => $path === null ? null : $this->relative((string)$path), 'op' => $kind, 'time' => time()];
        }
    }




    private function relative($path)
    {
        $dir = (string)$this->dbDir;
        if ($path === rtrim($dir, '/')) {
            return '.';
        }
        return strncmp($path, $dir, strlen($dir)) === 0 ? substr($path, strlen($dir)) : basename($path);
    }






    public function requireSync($fp, $path, $kind = 'file', $afterCommit = false)
    {
        if ($this->durable && !$this->trySync($fp, $path, $kind)) {
            throw $this->failure($kind, $path, $afterCommit);
        }
    }





    public function trySync($fp, $path, $kind = 'file'): bool
    {
        if (!$this->durable) {
            return true;
        }
        $ok = ($kind === 'dir' ? $this->syncDirectory($path) : $this->syncHandle($fp, $path)) === true;
        $this->noteRequired($kind, $ok);
        return $ok;
    }





    public function noteRequired($kind, bool $ok)
    {
        foreach ($this->lockRegistry as $lock => $entry) {
            if ($entry['mode'] === LOCK_EX && isset($entry['syncs'])) {
                $this->lockRegistry[$lock]['syncs'][$kind] = ($entry['syncs'][$kind] ?? true) && $ok;
            }
        }
    }





    public function syncUndo($fp, $path): bool
    {
        return !$this->durable || $this->syncHandle($fp, $path) === true;
    }




    public function failure($kind, $path, $afterCommit, ?\Throwable $previous = null): \RuntimeException
    {
        $what = ($kind === 'dir' ? 'the directory ' : '') . $this->relative((string)$path);
        if ($afterCommit) {
            return new \RuntimeException("noneDB: fsync of {$what} failed after the commit point: the outcome is unknown, read the state again (docs/DURABILITY.md §2)", \noneDB::OUTCOME_UNKNOWN, $previous);
        }
        return new \RuntimeException("noneDB: fsync of {$what} failed; the write was rolled back (docs/DURABILITY.md §2)", \noneDB::DURABILITY_FAILED, $previous);
    }





    public function renameWithRetry($from, $to)
    {
        $retry = PHP_OS_FAMILY === 'Windows';
        $started = microtime(true);
        foreach ([0, 5, 10, 20, 40, 80, 160] as $i => $delay) {
            if ($delay > 0) {
                if (!$retry || ($this->lockTimeout > 0 && microtime(true) - $started + $delay / 1000 > $this->lockTimeout)) {
                    return false;
                }
                usleep($delay * 1000);
                clearstatcache(true, $from);
                if (!file_exists($from)) {
                    return false;
                }
            }
            if (@rename($from, $to)) {
                return true;
            }
        }
        return false;
    }






    public function finishOperation($op, $dbname, array $syncs, $outcome, $reason = null, array $more = [])
    {
        $required = [];
        $completed = [];
        if ($syncs) {
            foreach (['file', 'dir'] as $kind) {
                if (isset($syncs[$kind])) {
                    $required[] = $kind;
                    if ($syncs[$kind]) {
                        $completed[] = $kind;
                    }
                }
            }
        }
        $this->lastOperation = ['op' => $op, 'db' => (string)$dbname, 'outcome' => $outcome,
            'required' => $required, 'completed' => $completed, 'reason' => $reason] + $more;
    }





    public function getDurability(): array
    {
        $os = \noneDB\Internal\Config\Configuration::osFamily();
        $note = \noneDB\Internal\Config\Configuration::platformNote($os);
        return [
            'mode' => $this->durable ? 'durable' : 'performance',
            'platform' => ['os' => $os, 'durableSupported' => \noneDB\Internal\Config\Configuration::durableSupported(),
                'notes' => $note === '' ? [] : ['durable mode is not supported here: ' . $note]],
            'lastOperation' => $this->lastOperation,
            'lastSyncError' => $this->lastSyncError,
            'syncs' => $this->syncStats,
        ];
    }
}
}
namespace noneDB\Internal\Index {

use noneDB\Internal\Storage\Segments;

use function abs, array_fill_keys, array_flip, array_intersect, array_intersect_key, array_key_exists, array_keys,
array_map, array_merge, array_multisort, array_slice, array_sum, array_unique, array_values, bin2hex,
clearstatcache, count, fclose, fgets, file_exists, file_get_contents, filesize, fopen, fread, fseek, fstat, hex2bin,
in_array, intdiv, is_array, is_float, is_int, is_nan, is_null, is_numeric, is_scalar, is_string, json_decode,
ksort, max, random_bytes, sort, strcmp, strlen, strpos, substr, time, unpack;

use const SORT_NUMERIC, SORT_STRING;




final class FieldIndex
{

    private $k;

    private $rt;

    private $fieldIndexCache;
    private $fieldIndexEnabled;
    private $indexCache;
    private $verifiedIndexes;
    private $cacheGrew;
    private $cacheTick;
    private $cacheTouch;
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
        $this->metrics = &$rt->metrics;
        $this->multiLock = &$rt->multiLock;
        $this->noWrites = &$rt->noWrites;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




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















    public function getIndexManifestPath($dbname)
    {
        return $this->layout->genPath($dbname, 'indexes.json');
    }





    public function getIndexManifest($dbname)
    {
        $path = $this->getIndexManifestPath($dbname);
        if (isset($this->fieldIndexCache[$path])) {
            $this->cacheTouch[$path] = ++$this->cacheTick;
            return $this->fieldIndexCache[$path];
        }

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

                throw new \RuntimeException("noneDB: failed to remove the index list of database '{$dbname}'");
            }
        } elseif (!$this->io->atomicWrite($path, $file, false, 'durable')) {
            throw new \RuntimeException("noneDB: failed to write index list of database '{$dbname}'");
        }
        $this->fieldIndexCache[$path] = ['fields' => $file['fields'], 'spatial' => $file['spatial'],
            'spatialOptions' => $file['spatialOptions']];
        $this->segments->noteFile($dbname, Segments::INDEXES, !empty($file['fields']) || !empty($file['spatial']));
    }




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




    public function getFieldIndexPath($dbname, $field, $shardId = null)
    {
        return $this->secondary->secondaryPath($dbname, 'fx', $field, $shardId);
    }




    public function isIndexableValue($value)
    {
        return is_scalar($value) || is_null($value);
    }






    public function newFieldIndex($field)
    {
        return ['kind' => 'fx', 'field' => (string)$field, 's' => 0, 'ck' => -1, 'e' => null, 'b' => [], 'mk' => -1,
            'rev' => null, 'views' => null, 'bytes' => 0, 'file' => null, 'idsAt' => null];
    }





    public function buildSegmentFieldIndex($dbname, $shardId, $field)
    {
        $key = $this->secondary->keyIndexWithEpoch($dbname, $shardId);
        $index = $this->newFieldIndex($field);


        $field = (string)$field;
        $path = strpos($field, '.') !== false;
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







    private function fieldIndexApply(array &$index, $key, $record, array &$drop)
    {
        $field = $index['field'];
        $value = $record === null ? null : \noneDB\Internal\Query\Values::fieldValue($record, $field, $has);
        $new = $record !== null && $has && $this->isIndexableValue($value) ? \noneDB\Internal\Query\Values::valueKey($value) : null;
        if ($key > $index['mk']) {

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
            return;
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
                    $index['idsAt'] = null;
                }
            }
            unset($index['rev'][$key]);
        }
        if ($new !== null) {
            if (isset($drop[$new][$key])) {
                unset($drop[$new][$key]);
            } else {
                $this->fieldIndexAdd($index, $new, $key);
            }
            $index['rev'][$key] = $new;
        }
    }





    private function dropKeys(array &$index, array $drop)
    {
        foreach ($drop as $bucket => $gone) {
            $keys = [];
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






    private function readFieldIndex($dbname, $field, $shardId = null, $path = null, $key = null)
    {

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
                    unset($index['due'], $this->fieldIndexCache[$path]['due']);
                    if ($this->secondary->maybeSecondaryReaderCheckpoint($dbname, $shardId, 'fx', $field, $index)) {
                        $this->fieldIndexCache[$path]['due'] = true;
                    }
                    return $this->fieldIndexCache[$path];
                }
                return $index;
            }
            if ($index['e'] !== null && $index['e'] === $key['e'] && $index['s'] <= (int)$key['s']) {
                $this->metrics['hits']++;
                if ($index['s'] < (int)$key['s']) {
                    unset($this->fieldIndexCache[$path], $index['due']);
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
        unset($this->fieldIndexCache[$path . '#pg']);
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
            $this->fieldIndexApply($index, $k, $record, $drop);
        }
        $this->dropKeys($index, $drop);
        $index['s'] = $to;
    }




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

        $old = $index['file'] === null ? null : $this->secondary->readSecondaryFile($path);
        if ($old !== null && ($old[0]['w'] ?? null) === $index['file']) {
            $body = $old[1];
            [$pg, $c, $n] = [$old[0]['pg'], $old[0]['c'], $old[0]['n']];
        } else {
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




    private static function bucketNumber($bucket)
    {
        if ($bucket[0] === 'i') {
            return (int)substr($bucket, 1);
        }
        $unpacked = unpack('E', (string)hex2bin(substr($bucket, 1)));
        return $unpacked === false ? 0.0 : $unpacked[1];
    }





    public function deleteFieldIndexFile($dbname, $field, $shardId = null)
    {
        $path = $this->getFieldIndexPath($dbname, $field, $shardId);
        clearstatcache(true, $path);
        return !file_exists($path) || $this->io->fsUnlink($path);
    }





    public function getIndexedFields($dbname)
    {
        return $this->getIndexManifest($dbname)['fields'];
    }





    public function isFieldIndexed($dbname, $field)
    {
        return in_array((string)$field, $this->getIndexedFields($dbname), true);
    }




    public function invalidateFieldIndexCache($dbname)
    {
        $prefix = $this->layout->dbHome($dbname);
        foreach (array_keys($this->fieldIndexCache) as $key) {
            if (strpos($key, $prefix) === 0) {
                unset($this->fieldIndexCache[$key]);
            }
        }
    }






    public function ensureSegmentFieldIndex($dbname, $shardId, $field, $path = null, $key = null)
    {
        $index = $this->readFieldIndex($dbname, $field, $shardId, $path, $key);
        if ($index !== null) {
            return $index;
        }
        if ($this->noWrites > 0 || $this->multiLock > 0) {
            return null;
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





    public function fieldIndexKeys(array $index, $value)
    {
        $keys = $index['b'][is_string($value) ? 's' . $value : \noneDB\Internal\Query\Values::valueKey($value)] ?? [];
        return is_int($keys) ? [$keys] : $keys;
    }








    private function pointKeys($dbname, $shardId, $field, $value, $path, $key = null)
    {
        $key = $key ?? $this->checkpoints->readJsonlIndex($dbname, $shardId);
        if ($key === null) {
            return null;
        }
        $pk = $path . '#pg';
        $paged = $this->fieldIndexCache[$pk] ?? null;
        if ($paged !== null && $key['e'] !== null && ($paged['fit'] ?? null) === $key['e']) {
            $this->cacheTouch[$pk] = ++$this->cacheTick;
            $this->metrics['hits']++;
        } elseif (($paged = $this->openPagedIndex($dbname, $shardId, $path, $field, $key)) === null) {
            return null;
        }



        $end = (int)$key['s'];
        if ($end < $paged['h']['s']
            || ($end !== $paged['h']['s'] && $this->secondary->secondaryTailIsLong($paged['h']['s'], $end, $paged['size']))) {
            return null;
        }
        if ($paged['ses'] !== $this->sessionCounter) {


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

            $paged = $this->openPagedIndex($dbname, $shardId, $path, $field, $key);
            $found = $paged === null ? null : $this->pagedLookup($path, $bucket);
        }
        if (!is_array($found)) {
            unset($this->fieldIndexCache[$pk]);
            return null;
        }
        $covered = $this->fieldIndexCache[$pk]['h']['s'];
        if ($end < $covered) {
            return null;
        }
        if ($end === $covered) {
            return $found;
        }




        $paged = null;
        $tail = &$this->fieldIndexCache[$pk]['tail'];
        $known = count($tail['last'] ?? []);
        if ($tail === null || $tail['to'] > $end) {


            $tail = ['to' => $covered, 'last' => [], 'by' => []];
        }
        if ($tail['to'] !== $end) {
            foreach ($this->secondary->segmentTail($dbname, $shardId, $tail['to'], $end) as [$k, $record]) {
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


    private const ENTRIES_PER_LOOKUP = 20;


    private const RAW_BODY = 262144;


    public const WHOLE_AT_FIRST_USE = 65536;







    private function wholeAtFirstUse($path)
    {
        if ($this->sessionCounter < 2) {
            return false;
        }
        $kept = $this->fieldIndexCache[$path . '#pg'] ?? null;
        $size = $kept === null ? @filesize($path) : $kept['at'] + $kept['size'];
        return $size !== false && $size <= self::WHOLE_AT_FIRST_USE && \noneDB\Internal\Cache\CacheManager::decodeFits(16 * $size);
    }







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


            $entry = ['h' => $header, 'id' => substr($line, 0, $w + 6 + strlen($header['w'])), 'at' => strlen($line), 'pages' => [], 'dirs' => [],
                'size' => (int)$header['pg']['root'][0] + (int)$header['pg']['root'][1], 'bytes' => 2 * strlen($line), 'uses' => 0, 'ses' => -1];
            if ((fstat($fp)['size'] ?? null) !== $entry['at'] + $entry['size']) {
                fclose($fp);
                return null;
            }

            [$offset, $length] = $header['pg']['root'];
            fseek($fp, $entry['at'] + (int)$offset);
            $root = PagedFile::open((string)fread($fp, (int)$length));
            $this->cache->noteIndexRead((int)$length, 1);
            $children = $root === null || $header['pg']['levels'] === 0 ? null : PagedFile::directory($root);
            if ($root !== null && ($header['pg']['levels'] === 0 || $children !== null)) {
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







    private function pagedLookup($path, $bucket)
    {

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

            return PagedFile::fxMember($kept['raw'], $bucket, $offset, $offset + $length - 4);
        }
        unset($kept);
        $entry = &$this->fieldIndexCache[$path . '#pg'];
        [$offset, $length] = $pg['root'];
        $fp = null;
        try {
            for ($level = (int)$pg['levels']; $level > 0; $level--) {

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

            $page = $entry['pages'][$offset] ?? null;
            if ($page === null) {
                $page = $this->readPage($path, $entry, $fp, $offset, $length);
                if (!is_string($page)) {
                    return $page;
                }
                if (isset($entry['raw'])) {
                    $entry['ok'][$offset] = true;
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






    private function readPage($path, array &$entry, &$fp, $offset, $length)
    {
        if ($length < 1 || $offset + $length > $entry['size']) {
            return null;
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


            fseek($fp, $entry['at']);
            $raw = (string)fread($fp, $entry['size']);
            $this->cache->noteIndexRead(strlen($raw));
            if (strlen($raw) === $entry['size']) {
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
            $this->cacheGrew = true;
        }
        return $page;
    }




    public function decodeFieldIndexBody(array $header, $body)
    {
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







    public function segmentCandidates($dbname, $shardId, array $usable, $key = null)
    {
        $candidates = null;
        foreach ($usable as $field => $value) {


            $path = $this->getFieldIndexPath($dbname, (string)$field, $shardId);
            $keys = isset($this->fieldIndexCache[$path]) || $this->wholeAtFirstUse($path)
                ? null : $this->pointKeys($dbname, $shardId, (string)$field, $value, $path, $key);
            if ($keys === null) {
                try {
                    $index = $this->ensureSegmentFieldIndex($dbname, $shardId, $field, $path, $key);
                } catch (\Throwable $e) {
                    if ($e->getCode() === \noneDB::LOCK_FAILED) {
                        throw $e;
                    }
                    $index = null;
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
        $buckets = null;
        foreach ($conditions as $op => $operand) {
            if (!in_array($op, ['$gt', '$gte', '$lt', '$lte'], true)) {
                return null;
            }
            $found = $this->rangeBuckets($views, $op, $operand);
            if ($found === null) {
                return null;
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





    public static function version($field): int
    {
        return strpos((string)$field, '.') === false ? 1 : 2;
    }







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
                continue;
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






    private function fieldIndexViews(array $index)
    {
        if ($index['views'] !== null) {
            return $index['views'];
        }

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







    private function rangeBuckets(array $views, $op, $operand)
    {
        if (is_float($operand) && is_nan($operand)) {
            return [];
        }
        if (is_int($operand) || is_float($operand) || (is_string($operand) && is_numeric($operand))) {
            $x = (float)$operand;

            $slack = abs($x) >= 9007199254740992.0 ? max(1.0, abs($x) * 4.0e-16) : 0.0;
            [$from, $length] = $this->rangeSlice($views['num'], $op, $x, $slack);
            $found = array_fill_keys(array_slice($views['numIds'], $from, $length), true);
            if (is_string($operand)) {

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


    public function shardFieldIndex($dbname, $shardId, $field)
    {
        $index = $this->readFieldIndex($dbname, $field, $shardId);
        if ($index === null) {
            $index = $this->buildSegmentFieldIndex($dbname, $shardId, $field);
            $this->writeFieldIndex($dbname, $field, $index, $shardId);
        }
        return $index;
    }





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
}
namespace noneDB\Internal\Index {

use function array_fill_keys, array_flip, array_intersect, array_key_exists, array_keys, array_merge, array_values,
basename, bin2hex, chr, clearstatcache, count, end, fclose, fgets, file_exists, filesize, fopen, fread, fseek, fstat,
hash, in_array, intdiv, is_array, is_int, is_resource, is_scalar, is_string, ksort, max, memory_get_usage, min,
preg_match, random_bytes, sort, str_repeat, strlen, strncmp, strpos, substr, unpack;

use const PHP_SAPI;




final class GlobalFieldIndex
{

    private $k;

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





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->dataEpochs = &$k->dataEpochs;
        $this->dataSizes = &$k->dataSizes;
        $this->fieldIndexCache = &$k->fieldIndexCache;
        $this->fieldIndexEnabled = &$k->fieldIndexEnabled;
        $this->globalSkip = &$k->globalSkip;
        $this->globalSpatialIndexCache = &$k->globalSpatialIndexCache;
        $this->indexCache = &$k->indexCache;
        $this->segWrites = &$k->segWrites;
        $this->verifiedIndexes = &$k->verifiedIndexes;
        $this->cacheGrew = &$rt->cacheGrew;
        $this->sessionCounter = &$rt->sessionCounter;
        $this->cacheTick = &$rt->cacheTick;
        $this->cacheTouch = &$rt->cacheTouch;
        $this->indexTokens = &$rt->indexTokens;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->metrics = &$rt->metrics;
        $this->multiLock = &$rt->multiLock;
        $this->noWrites = &$rt->noWrites;
        $this->secondaryChecked = &$rt->secondaryChecked;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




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













    public function getGlobalFieldIndexPath($dbname, $field)
    {
        return $this->secondary->secondaryPath($dbname, 'gfx', $field);
    }





    private function readGlobalFieldIndex($dbname, $field, $path = null)
    {
        $path = $path ?? $this->getGlobalFieldIndexPath($dbname, $field);
        $this->cacheTouch[$path] = ++$this->cacheTick;
        if (array_key_exists($path, $this->fieldIndexCache)) {
            $this->metrics['hits']++;
            return $this->fieldIndexCache[$path];
        }
        $this->metrics['misses']++;
        $global = $this->globalFieldHeader($path, $field);
        $this->fieldIndexCache[$path] = $global;
        unset($this->globalSkip[$this->locks->getLockPath($dbname)][$path]);
        $this->cacheGrew = true;
        return $global;
    }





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






    public function globalFieldFile($dbname, $field)
    {
        $path = $this->getGlobalFieldIndexPath($dbname, $field);
        $global = $this->globalFieldHeader($path, $field);
        return $global === null ? null : $global + ['path' => $path];
    }













    public function globalFilterLacks(array $global, int $shardId, array $covered, array &$verified)
    {
        $rb = $global['width'] >> 3;
        $per = ShardFilters::pageRows($global['bits'], $global['width']);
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
            $read = -1;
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


    private static function isSize($n, $min)
    {
        return is_int($n) && $n >= $min && ($n & ($n - 1)) === 0;
    }


    private static function globalBodyBytes($bits, $width)
    {
        $per = ShardFilters::pageRows($bits, $width);
        return intdiv($bits, $per) * ($per * ($width >> 3) + 4);
    }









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
            fclose($source);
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





    public function updateGlobalFieldShard($dbname, $field, $shardId, array $index)
    {
        $entry = $this->globalEntry($dbname, $shardId, $index);
        $hotKey = $this->getGlobalFieldIndexPath($dbname, $field) . '#hot';
        if (isset($this->fieldIndexCache[$hotKey])) {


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
                            sort($hot['map'][$bucket]);
                        }
                    }
                }
                $hot['sh'][$shardId] = $entry;
            }
            unset($hot, $this->globalSkip[$this->locks->getLockPath($dbname)][$hotKey]);
        }
        $global = $this->readGlobalFieldIndex($dbname, $field);
        if ($global === null) {

            $this->deferGlobalWrite($dbname, 'gfx', $field, ['le' => null, 'sh' => [], 'bits' => 64, 'width' => 8, 'id' => null, 'cols' => [], 'grow' => true]);
            return;
        }
        $global = $this->secondary->freshGlobalEntries($dbname, $global);
        if ($entry === null) {
            unset($global['sh'][$shardId], $global['cols'][$shardId]);
        } elseif (self::sameIdsSince($index, $global['sh'][$shardId] ?? null)) {
            $global['sh'][$shardId] = $entry;
        } elseif (32 * count($index['b']) > $global['bits'] || $shardId >= $global['width']) {



            $global['grow'] = true;
        } else {
            $global['cols'][$shardId] = ShardFilters::filter(array_keys($index['b']), $global['bits']);
            $global['sh'][$shardId] = $entry;
        }
        $this->deferGlobalWrite($dbname, 'gfx', $field, $global);
    }






    private static function sameIdsSince(array $index, ?array $entry)
    {
        return $entry !== null && $index['idsAt'] !== null && $entry['e'] === $index['e'] && $entry['s'] >= $index['idsAt'];
    }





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






    private function globalEntry($dbname, $shardId, array $index)
    {
        if ($index['e'] === null) {
            return null;
        }
        $crc = $this->checkpoints->segmentCrc($this->segments->segDataPath($dbname, $shardId), (int)$index['s']);
        return $crc === null ? null : ['s' => (int)$index['s'], 'e' => $index['e'], 'h' => $crc];
    }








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
                $sh[$shardId] = $entry;
            }
            $this->cache->evictBetweenSegments();
        }
        $bits = ShardFilters::size(32 * $largest, 64);
        $width = ShardFilters::size(empty($shards) ? 1 : end($shards) + 1, 8);
        $rb = $width >> 3;
        $per = ShardFilters::pageRows($bits, $width);
        $pages = intdiv($bits, $per);
        $limit = \noneDB\Internal\Cache\CacheManager::cacheLimitBytes();
        $part = $limit > 0 ? max(1, intdiv(intdiv($limit, 4), $per * $rb)) : $pages;


        $keep = $limit > 0 ? min(16384, intdiv($limit, 1024)) : 16384;
        $this->writeGlobalFile($dbname, $field, $path, $sh, $bits, $width, (function () use ($dbname, $field, $sh, $bits, $rb, $per, $pages, $part, $keep) {
            $mask = ($bits - 1) & 0xFFFFFFFF;

            $withBit = [];
            for ($bit = 0; $bit < 8; $bit++) {
                for ($byte = 0; $byte < 256; $byte++) {
                    $withBit[$bit][chr($byte)] = chr($byte | (1 << $bit));
                }
            }
            for ($first = 0; $first < $pages; $first += $part) {
                $lo = $first * $per;
                $hi = min($pages, $first + $part) * $per;
                $rows = str_repeat("\0", ($hi - $lo) * $rb);
                $seen = [];
                $kept = 0;
                foreach (array_keys($sh) as $shardId) {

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




    public function globalEntryFits($dbname, $shardId, array $entry, $lockEpoch)
    {
        $lock = $this->lockRegistry[$this->locks->getLockPath($dbname)] ?? null;
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        if ($lockEpoch !== null && $lock !== null && $this->locks->registryEpoch($this->locks->getLockPath($dbname)) === $lockEpoch) {
            return true;
        }
        if (($this->dataEpochs[$dataPath] ?? null) === null) {
            $this->dataEpochs[$dataPath] = $this->segmentEpochOnDisk($dbname, $shardId);
        }
        if ($this->dataEpochs[$dataPath] !== $entry['e']) {
            return false;
        }
        $checked = $entry['e'] . ':' . $entry['s'] . ':' . $entry['h'];
        if (($this->secondaryChecked[$dataPath] ?? null) === $checked) {
            return true;
        }
        if ($this->checkpoints->segmentCrc($dataPath, (int)$entry['s']) !== $entry['h']) {
            return false;
        }
        $this->secondaryChecked[$dataPath] = $checked;
        return true;
    }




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









    private function globalCheckShards($dbname, array $global, $path, $lockPath)
    {
        $seq = $this->segWrites[$lockPath]['seq'] ?? 0;
        $state = $this->globalSkip[$lockPath][$path] ?? null;
        if ($state !== null && $state['seq'] === $seq) {
            return $state['check'];
        }
        if ($state === null) {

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
            if ($record !== null && $match($record)) {
                return true;
            }
        }
        return false;
    }






    public function targetShardsFromGlobalIndex($dbname, array $filters, bool $always = false)
    {
        if ((!$this->fieldIndexEnabled && !$always) || empty($filters)) {
            return null;
        }
        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        $targets = null;
        $lockPath = null;
        foreach ($filters as $field => $value) {
            if ($field === 'key' || !(is_scalar($value) || $value === null) || !in_array((string)$field, $manifest['fields'], true)) {
                continue;
            }

            $lockPath = $lockPath ?? $this->locks->getLockPath($dbname);
            $path = $this->layout->genDir($dbname) . 'indexes/' . ($this->indexTokens[(string)$field] ?? $this->secondary->indexToken($field)) . '.gfx';
            $bucket = is_string($value) ? 's' . $value : \noneDB\Internal\Query\Values::valueKey($value);

            $hotKey = $path . '#hot';
            $hot = $this->fieldIndexCache[$hotKey] ?? null;
            $held = null;
            if ($hot === null) {
                $global = $this->fieldIndexCache[$path] ?? null;
                if (isset($global['body']) && empty($global['cols']) && array_key_exists($hotKey, $this->fieldIndexCache)) {

                    $this->cacheTouch[$path] = ++$this->cacheTick;
                    $this->metrics['hits']++;
                    $held = ShardFilters::holdersIn($global['body'], $global['bits'], $global['width'] >> 3, $bucket);
                } else {
                    $global = $this->readGlobalFieldIndex($dbname, $field, $path);
                    if ($global !== null && isset($global['ses']) && $global['ses'] !== $this->sessionCounter) {
                        $this->fieldIndexCache[$path]['ses'] = $this->sessionCounter;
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

                unset($this->fieldIndexCache[$path]);
                $global = $this->readGlobalFieldIndex($dbname, $field, $path);
                $held = $global === null ? null : $this->globalHolders($path, $bucket);
            }
            if (!is_array($held)) {

                if ($this->noWrites > 0 || $this->multiLock > 0) {
                    continue;
                }
                try {
                    $global = $this->locks->withLock($dbname, true, function () use ($dbname, $field) {
                        return $this->rebuildGlobalFieldIndex($dbname, $field);
                    }, 'buildFieldIndex');
                } catch (\RuntimeException $e) {
                    if ($e->getCode() !== 0) {
                        throw $e;
                    }
                    continue;
                }
                $held = $this->globalHolders($path, $bucket);
                if (!is_array($held)) {
                    continue;
                }
            }

            $state = $this->globalSkip[$lockPath][$path] ?? null;
            $check = $state !== null && $state['seq'] === ($this->segWrites[$lockPath]['seq'] ?? 0)
                ? $state['check'] : $this->globalCheckShards($dbname, $global, $path, $lockPath);
            $shards = empty($check) ? $held : $this->withTailHolders($dbname, $field, $bucket, $global, $held, $check);
            $targets = $targets === null ? $shards : array_values(array_intersect($targets, $shards));
        }
        return $targets;
    }







    private function withTailHolders($dbname, $field, $bucket, array $global, array $held, array $check)
    {
        $holds = $held === [] ? [] : array_flip($held);
        $more = [];
        foreach ($check as $shardId => $tail) {
            if (isset($holds[$shardId])) {
                continue;
            }
            if ($tail && isset($global['sh'][$shardId])) {


                $index = $this->checkpoints->readJsonlIndex($dbname, $shardId);
                if ($index !== null && !$this->secondary->tailHolds($dbname, $shardId, (int)$global['sh'][$shardId]['s'], (int)$index['s'], $field, $bucket)) {
                    continue;
                }
            }
            $more[] = $shardId;
        }
        if ($more === []) {
            return $held;
        }
        $shards = array_merge($held, $more);
        sort($shards);
        return $shards;
    }


    private const EXACT_MAP_RECORDS = 1000000;













    private function globalHotMap($dbname, $field, $key, array $global)
    {
        if (array_key_exists($key, $this->fieldIndexCache)) {
            return null;
        }
        if (!isset($global['uses']) || $global['uses'] < 2 || $this->noWrites > 0 || $this->multiLock > 0) {
            return null;
        }


        $sapi = PHP_SAPI;
        $records = self::EXACT_MAP_RECORDS;
        if ($sapi !== 'cli' || (int)($this->shardMeta->getCachedMeta($dbname)['totalRecords'] ?? 0) > $records) {
            $this->fieldIndexCache[$key] = null;
            return null;
        }
        $limit = \noneDB\Internal\Cache\CacheManager::cacheLimitBytes();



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
                    $buckets = $held['b'];
                } else {
                    $file = $this->secondary->readSecondaryFile($path);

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
                $this->fieldIndexCache[$key] = null;
                return null;
            }
        }
        $this->fieldIndexCache[$key] = $hot;
        $this->cacheTouch[$key] = ++$this->cacheTick;
        $this->cacheGrew = true;
        return $hot;
    }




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
}
namespace noneDB\Internal\Index {

use function array_pop, array_values, count, crc32, intdiv, is_array, is_int, is_string, json_decode,
json_encode, ord, pack, strcmp, strcspn, strlen, strpos, strrpos, substr, unpack;

use const JSON_UNESCAPED_LINE_TERMINATORS, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE;




final class PagedFile
{

    public const PAGE = 4096;


    public const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;


    private static function seal(array $entries): string
    {
        $data = '';
        $starts = [];
        foreach ($entries as $entry) {
            $starts[] = strlen($data);
            $data .= $entry;
        }
        $data .= (empty($starts) ? '' : pack('V*', ...$starts)) . pack('v', count($starts));
        return $data . pack('V', crc32($data));
    }


    private static function fits(int $bytes, int $count, string $entry): bool
    {
        return $bytes + strlen($entry) + 4 * ($count + 1) + 2 + 4 <= self::PAGE;
    }







    private static function pageEnd(string $json, int $at): int
    {
        $n = strlen($json);
        if ($n - $at <= self::PAGE - 6) {
            return $n;
        }
        for ($end = strrpos($json, ',"', $at + self::PAGE - 6 - $n); $end !== false && $end > $at; $end = strrpos($json, ',"', $end - 1 - $n)) {
            if ($json[$end + 2] !== ':') {
                return $end;
            }
        }
        for ($end = strpos($json, ',"', $at + 1); $end !== false; $end = strpos($json, ',"', $end + 1)) {
            if ($json[$end + 2] !== ':') {
                return $end;
            }
        }
        return $n;
    }


    private static function idAt(string $json, int $at): string
    {
        $close = $at + 1;
        while ($json[$close += strcspn($json, '"\\', $close)] === '\\') {
            $close += 2;
        }
        return json_decode(substr($json, $at, $close + 1 - $at));
    }






    public static function build(array $buckets): array
    {
        $json = substr((string)json_encode($buckets, self::JSON), 1, -1);
        $body = '';
        $level = [];
        for ($at = 0, $n = strlen($json); $at < $n; $at = $end + 1) {
            $end = self::pageEnd($json, $at);
            $page = '{' . substr($json, $at, $end - $at) . '}';
            $page .= pack('V', crc32($page));
            $level[] = [self::idAt($json, $at), strlen($body), strlen($page)];
            $body .= $page;
        }
        if (empty($level)) {
            $body = '{}' . pack('V', crc32('{}'));
            $level[] = ['', 0, strlen($body)];
        }
        $data = strlen($body);
        $pages = count($level);
        $levels = 0;
        while (count($level) > 1) {
            $levels++;
            $next = [];
            $current = [];
            $bytes = 0;
            $first = '';
            foreach ($level as [$id, $offset, $length]) {
                $entry = pack('V', strlen($id)) . $id . pack('V2', $offset, $length);

                if (count($current) >= 2 && !self::fits($bytes, count($current), $entry)) {
                    $page = self::seal($current);
                    $next[] = [$first, strlen($body), strlen($page)];
                    $body .= $page;
                    $current = [];
                    $bytes = 0;
                }
                if (empty($current)) {
                    $first = $id;
                }
                $current[] = $entry;
                $bytes += strlen($entry);
            }
            $page = self::seal($current);
            $next[] = [$first, strlen($body), strlen($page)];
            $body .= $page;
            $pages += count($next);
            $level = $next;
        }
        return [$body, ['root' => [$level[0][1], $level[0][2]], 'levels' => $levels, 'pages' => $pages, 'data' => $data]];
    }


    public static function validTree($pg): bool
    {
        return is_array($pg) && is_int($pg['root'][0] ?? null) && is_int($pg['root'][1] ?? null) && $pg['root'][1] > 0
            && is_int($pg['levels'] ?? null) && $pg['levels'] >= 0 && $pg['levels'] < 64;
    }


    public static function open($bytes): ?string
    {
        if (!is_string($bytes) || strlen($bytes) < 6) {
            return null;
        }
        return crc32($bytes) === \noneDB\Internal\Storage\KeyIndex::CRC_RESIDUE ? substr($bytes, 0, -4) : null;
    }


    private static function tableAt(string $page): ?int
    {
        $len = strlen($page);
        $at = $len - 2 - 4 * (ord($page[$len - 2]) | (ord($page[$len - 1]) << 8));
        return $at < 0 ? null : $at;
    }


    public static function child(array $children, string $id): array
    {
        $lo = 0;
        $hi = count($children) - 1;
        $found = -1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            if (strcmp($children[$mid][0], $id) <= 0) {
                $found = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        return $found < 0 ? [] : [$children[$found][1], $children[$found][2]];
    }


    private static function checkedStarts(string $page, array $starts, int $table): bool
    {
        if (count($starts) !== intdiv(strlen($page) - 2 - $table, 4)) {
            return false;
        }
        return $starts === [] || array_values(unpack('V' . count($starts), $page, $table)) === $starts;
    }


    public static function directory(string $page): ?array
    {
        $table = self::tableAt($page);
        if ($table === null) {
            return null;
        }
        $children = [];
        $starts = [];
        for ($o = 0; $o < $table;) {
            $starts[] = $o;
            if ($o + 12 > $table || $o + 12 + ($n = unpack('V', $page, $o)[1]) > $table) {
                return null;
            }
            $child = unpack('V2', $page, $o + 4 + $n);
            $children[] = [substr($page, $o + 4, $n), $child[1], $child[2]];
            $o += 12 + $n;
        }
        return self::checkedStarts($page, $starts, $table) ? $children : null;
    }








    public static function fxMember(string $page, string $id, int $start = 0, ?int $end = null): ?array
    {

        static $lastId = null, $lastTail = null;
        if ($id !== $lastId) {
            $name = json_encode($id, self::JSON);
            if ($name === false) {
                return [];
            }
            $lastId = $id;
            $lastTail = substr($name, 1) . ':';
        }
        $tail = $lastTail;

        if ($start > 0 || ($end !== null && $end < strlen($page))) {
            $page = substr($page, $start, ($end ?? strlen($page)) - $start);
        }
        for ($at = strpos($page, $tail, 2); $at !== false; $at = strpos($page, $tail, $at + 1)) {
            if ($page[$at - 1] === '"' && ($page[$at - 2] === ',' || $page[$at - 2] === '{')) {
                return self::fxKeysAt($page, $at + strlen($tail));
            }
        }
        return [];
    }


    private static function fxKeysAt(string $page, int $at): ?array
    {
        if (($page[$at] ?? '') === '[') {
            $close = strpos($page, ']', $at);
            $length = $close === false ? 0 : $close + 1 - $at;
        } else {
            $length = strcspn($page, ',}', $at);
        }
        $keys = $length > 0 ? json_decode(substr($page, $at, $length), true) : null;
        if (is_int($keys)) {
            return [$keys];
        }
        return is_array($keys) ? $keys : null;
    }






    public static function fxMembersInto(string $page, array &$map): bool
    {
        if ($page === '{}') {
            return true;
        }
        $members = json_decode($page, true);
        if (!is_array($members) || json_encode($members, self::JSON) !== $page) {
            return false;
        }
        $map += $members;
        return true;
    }





    public static function dataPages(string $body, array $pg): ?array
    {
        if (!self::validTree($pg)) {
            return null;
        }


        $pages = [];
        $stack = [[$pg['root'][0], $pg['root'][1], $pg['levels']]];
        while (!empty($stack)) {
            [$offset, $length, $level] = array_pop($stack);
            if ($level === 0) {
                $pages[] = [$offset, $length];
                continue;
            }
            $data = self::open(substr($body, $offset, $length));
            $children = $data === null ? null : self::directory($data);
            if ($children === null) {
                return null;
            }
            for ($i = count($children) - 1; $i >= 0; $i--) {
                $stack[] = [$children[$i][1], $children[$i][2], $level - 1];
            }
        }
        $expected = 0;
        foreach ($pages as [$offset, $length]) {
            if ($offset !== $expected) {
                return null;
            }
            $expected += $length;
        }
        return $expected === ($pg['data'] ?? -1) ? $pages : null;
    }
}
}
namespace noneDB\Internal\Index {

use function array_diff, array_values, count, in_array, is_int, is_string, sort;




final class FieldIndexApi
{

    private $k;

    private $rt;

    private $autoCreateDB;
    private $buffer;
    private $cache;
    private $db;
    private $fieldIndex;
    private $globalFieldIndex;
    private $layout;
    private $locks;
    private $records;
    private $rules;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->cache, $this->db, $this->fieldIndex, $this->globalFieldIndex, $this->layout, $this->locks, $this->records, $this->rules, $this->segments);
    }





    public function bind(): void
    {
        $this->autoCreateDB = &$this->k->autoCreateDB;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->cache = null;
        $this->db = null;
        $this->fieldIndex = null;
        $this->globalFieldIndex = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->rules = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }











    public function createFieldIndex($dbname, $field)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname, $field) {
            return $this->createFieldIndexUnlocked($dbname, $field);
        }, 'createFieldIndex');
    }




    public function createFieldIndexUnlocked($dbname, $field)
    {
        if (!is_string($field) || $field === '' || $field === 'key') {
            return ['success' => false, 'indexed' => 0, 'error' => 'Invalid field name'];
        }
        if ($this->segments->dbExists($dbname) && $this->fieldIndex->isFieldIndexed($dbname, $field)) {
            $this->dropFieldIndexUnlocked($dbname, $field);
        }
        $this->buffer->flushPendingBuffers($dbname);
        if (!$this->segments->dbExists($dbname)) {
            if (!$this->autoCreateDB) {
                return ['success' => false, 'indexed' => 0, 'error' => 'Database does not exist'];
            }
            $this->db->createDBUnlocked($dbname);
        }

        $indexed = 0;
        $segments = $this->segments->listSegments($dbname);
        foreach ($segments as $segment) {
            $this->fieldIndex->deleteFieldIndexFile($dbname, $field, $segment);
            $index = $this->fieldIndex->buildSegmentFieldIndex($dbname, $segment, $field);
            $this->fieldIndex->writeFieldIndex($dbname, $field, $index, $segment);
            foreach ($index['b'] as $keys) {
                $indexed += is_int($keys) ? 1 : count($keys);
            }
            unset($index);
            $this->cache->evictBetweenSegments();
        }
        if ($this->segments->isSharded($dbname)) {
            $this->globalFieldIndex->deleteGlobalFieldIndex($dbname, $field);
            $this->globalFieldIndex->rebuildGlobalFieldIndex($dbname, $field);
        }

        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        $manifest['fields'][] = $field;
        $this->fieldIndex->saveIndexManifest($dbname, $manifest);

        $result = ['success' => true, 'indexed' => $indexed, 'error' => null];
        if ($this->segments->isSharded($dbname)) {
            $result['shards'] = count($segments);
        }
        return $result;
    }







    public function dropFieldIndex($dbname, $field)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname, $field) {
            if ($this->segments->dbExists($dbname) && $this->rules->usesField($dbname, $field)) {
                return ['success' => false, 'error' => "'{$field}' is used by a rule"];
            }
            return $this->dropFieldIndexUnlocked($dbname, $field);
        }, 'dropFieldIndex');
    }

    private function dropFieldIndexUnlocked($dbname, $field)
    {
        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        if (!in_array((string)$field, $manifest['fields'], true)) {
            return ['success' => false, 'error' => 'Index does not exist'];
        }
        $segments = $this->segments->listSegments($dbname);
        foreach ($segments as $segment) {
            $this->fieldIndex->deleteFieldIndexFile($dbname, $field, $segment);
        }
        $this->globalFieldIndex->deleteGlobalFieldIndex($dbname, $field);
        $manifest['fields'] = array_values(array_diff($manifest['fields'], [(string)$field]));
        $this->fieldIndex->saveIndexManifest($dbname, $manifest);
        $this->fieldIndex->invalidateFieldIndexCache($dbname);
        return ['success' => true, 'error' => null];
    }







    public function hasFieldIndex($dbname, $field)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field) {
            return $this->segments->dbExists($dbname) && $this->fieldIndex->isFieldIndexed($dbname, $field);
        });
    }






    public function getFieldIndexes($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname) {
            return $this->getFieldIndexesUnlocked($dbname);
        });
    }

    private function getFieldIndexesUnlocked($dbname)
    {
        if (!$this->segments->dbExists($dbname)) {
            return ['fields' => [], 'sharded' => false];
        }
        return ['fields' => $this->fieldIndex->getIndexedFields($dbname), 'sharded' => $this->segments->isSharded($dbname)];
    }







    public function rebuildFieldIndex($dbname, $field)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname, $field) {
            return $this->rebuildFieldIndexUnlocked($dbname, $field);
        }, 'rebuildFieldIndex');
    }

    private function rebuildFieldIndexUnlocked($dbname, $field)
    {
        if ($this->fieldIndex->isFieldIndexed($dbname, $field)) {
            $this->dropFieldIndexUnlocked($dbname, $field);
        }
        return $this->createFieldIndexUnlocked($dbname, $field);
    }










    public function getKeysFromFieldIndex($dbname, $field, $value, $shardId = null)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $value, $shardId) {
            return $this->getKeysFromFieldIndexUnlocked($dbname, $field, $value, $shardId);
        });
    }

    private function getKeysFromFieldIndexUnlocked($dbname, $field, $value, $shardId = null)
    {
        if (!$this->segments->dbExists($dbname) || !$this->fieldIndex->isFieldIndexed($dbname, $field) || !$this->fieldIndex->isIndexableValue($value)) {
            return null;
        }
        $segments = $shardId !== null ? [(int)$shardId] : $this->segments->listSegments($dbname);
        $keys = [];
        foreach ($segments as $segment) {
            if (!in_array($segment, $this->segments->listSegments($dbname), true)) {
                continue;
            }
            $index = $this->fieldIndex->ensureSegmentFieldIndex($dbname, $segment, $field);
            $found = $index === null ? null : $this->fieldIndex->fieldIndexKeys($index, $value);
            if ($found === null) {

                foreach ($this->records->eachSegmentBatch($dbname, $segment) as $batch) {
                    foreach ($batch as $key => $record) {
                        $held = \noneDB\Internal\Query\Values::fieldValue($record, $field, $has);
                        if ($has && $held === $value) {
                            $keys[] = (int)$key;
                        }
                    }
                }
                $this->cache->evictBetweenSegments();
                continue;
            }
            foreach ($found as $key) {
                $keys[] = (int)$key;
            }
            $this->cache->evictBetweenSegments();
        }
        sort($keys);
        return $keys;
    }
}
}
namespace noneDB\Internal\Index {

use noneDB\Internal\Query\Values;

use function array_merge, array_slice, basename, clearstatcache, count, fclose, fgets, file_get_contents, fopen, hash,
intdiv, is_array, is_int, is_string, json_decode, max, preg_match, preg_replace, stream_get_contents,
strlen, strpos, strtolower, substr;

use const LOCK_EX, LOCK_SH, PHP_INT_MAX;




final class SecondaryFiles
{

    private $k;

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





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->currentGenerations = &$k->currentGenerations;
        $this->fieldIndexCache = &$k->fieldIndexCache;
        $this->genPaths = &$k->genPaths;
        $this->indexCache = &$k->indexCache;
        $this->lockPaths = &$k->lockPaths;
        $this->spatialIndexCache = &$k->spatialIndexCache;
        $this->verifiedIndexes = &$k->verifiedIndexes;
        $this->cacheTick = &$rt->cacheTick;
        $this->indexTokens = &$rt->indexTokens;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->metrics = &$rt->metrics;
        $this->multiLock = &$rt->multiLock;
        $this->noWrites = &$rt->noWrites;
        $this->secondaryChecked = &$rt->secondaryChecked;
        $this->tailCache = &$rt->tailCache;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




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





    public function currentKeyIndex($dbname, $shardId)
    {
        $path = $this->checkpoints->getJsonlIndexPath($dbname, $shardId);
        if (isset($this->verifiedIndexes[$path], $this->indexCache[$path])) {
            $this->metrics['hits']++;
            return $this->indexCache[$path];
        }
        return $this->checkpoints->readJsonlIndex($dbname, $shardId);
    }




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






    public function writeSecondaryFile($dbname, $path, array $header, $body)
    {
        $line = $this->io->encodeHeader($header);
        if ($line === false || !$this->io->writeDerivedFile($path, $line . "\n" . $body)) {
            throw new \RuntimeException("noneDB: failed to write index " . basename($path) . " of database '{$dbname}'");
        }
    }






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
        $checked = $index['e'] . ':' . $header['s'] . ':' . $header['h'];
        if (($this->secondaryChecked[$dataPath] ?? null) === $checked) {
            return true;
        }

        $known = $header['s'] === (int)$index['ck'] ? ($index['ckh'] ?? null) : null;
        if (($known ?? $this->checkpoints->segmentCrc($dataPath, $header['s'])) !== $header['h']) {
            return false;
        }
        $this->secondaryChecked[$dataPath] = $checked;
        return true;
    }


    private const TAIL_WINDOW = 32;










    public function segmentTail($dbname, $shardId, $from, $to)
    {
        if ($to <= $from) {
            return [];
        }
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        $range = $this->holdTail($dbname, $shardId, $dataPath, $from, $to);
        if ($range === null) {
            return $this->parseTail($dbname, $shardId, $dataPath, $from, $to)[0];
        }
        return $range[1] === count($this->tailCache[$dataPath][2])
            ? $this->tailCache[$dataPath][2] : array_slice($this->tailCache[$dataPath][2], $range[0], $range[1]);
    }






    public function tailHolds($dbname, $shardId, $from, $to, $field, $bucket)
    {
        if ($to <= $from) {
            return false;
        }
        $dataPath = $this->segments->segDataPath($dbname, $shardId);

        $known = isset($this->tailCache[$dataPath][4][$field]) && $this->tailCache[$dataPath][4][$field][0] === $from
            ? $this->tailCache[$dataPath][4][$field][1] : null;
        if ($known !== null && $known >= $to) {
            $this->tailCache[$dataPath][7] = ++$this->cacheTick;
            return isset($this->tailCache[$dataPath][4][$field][2][$bucket]);
        }
        $range = $this->holdTail($dbname, $shardId, $dataPath, $known ?? $from, $to);
        if ($range === null) {
            return true;
        }
        $entry = &$this->tailCache[$dataPath];
        if ($known === null) {
            $entry[4][$field] = [$from, $from, []];
        }
        for ($i = $range[0], $end = $range[0] + $range[1]; $i < $end; $i++) {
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

        $first = $from === $end ? $had : ($from === $entry[0] ? 0 : self::rowAt($entry[3], $from));
        $count = ($to === $entry[1] ? count($entry[2]) : self::rowAt($entry[3], $to)) - $first;
        if ($from < $entry[5]) {
            $entry[5] = $from;
        }
        if (++$entry[6] >= self::TAIL_WINDOW) {
            if ($entry[5] > $entry[0]) {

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





    private function parseTail($dbname, $shardId, $dataPath, $from, $to): array
    {
        $bytes = @file_get_contents($dataPath, false, null, $from, $to - $from);
        if ($bytes === false) {
            return [[], [], false];
        }
        $rows = [];
        $offsets = [];
        $pos = 0;
        $bounds = null;
        while (($newline = strpos($bytes, "\n", $pos)) !== false) {
            $json = substr($bytes, $pos, $newline - $pos);
            $start = $from + $pos;
            $pos = $newline + 1;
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





    public function secondaryTailIsLong($covered, $end, $fileBytes)
    {
        return $end - $covered >= max(self::SECONDARY_TAIL_BYTES, intdiv((int)$fileBytes, 4));
    }




    public static function isEntry($entry)
    {
        return is_int($entry['s'] ?? null) && $entry['s'] >= 0 && is_string($entry['e'] ?? null) && is_string($entry['h'] ?? null);
    }










    public function maybeSecondaryReaderCheckpoint($dbname, $shardId, $kind, $field, array $index)
    {
        $lock = $this->locks->getLockPath($dbname);
        if ($index['e'] === null
            || !$this->secondaryTailIsLong((int)$index['ck'], (int)$index['s'], (int)$index['bytes'])) {
            return false;
        }
        if ($this->noWrites > 0 || $this->multiLock > 0) {
            return true;
        }
        if (!isset($this->lockRegistry[$lock]) || $this->lockRegistry[$lock]['mode'] !== LOCK_SH) {
            return false;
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

        }
        return false;
    }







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

                    $paged = $this->fieldIndexCache[$path . '#pg'];
                    $cached = ['e' => $paged['h']['e'] ?? null, 'ck' => (int)$paged['h']['s'], 'bytes' => $paged['size']];
                }
                if ($cached === null || $cached['e'] !== $key['e']) {
                    continue;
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

                }
            }
        }
    }

















    public const SECONDARY_TAIL_BYTES = 65536;
}
}
namespace noneDB\Internal\Index {

use function array_chunk, array_fill, chr, chunk_split, crc32, hash, intdiv, max, min, ord, pack, sort, str_repeat, strlen,
strspn, strtr, substr, unpack;




final class ShardFilters
{

    private static $columnBytes = [];






    public static function probes(string $id, int $bits): array
    {
        $d = unpack('N2', hash('xxh3', $id, true));
        $y = $d[2] | 1;
        $rows = [];
        for ($i = 0; $i < 6; $i++) {
            $rows[] = (($d[1] + $i * $y) & 0xFFFFFFFF) & ($bits - 1);
        }
        return $rows;
    }








    public static function probeList(array $ids, int $bits): array
    {
        $mask = ($bits - 1) & 0xFFFFFFFF;
        $probes = [];
        foreach ($ids as $n => $id) {
            $d = unpack('N2', hash('xxh3', (string)$id, true));
            $y = $d[2] | 1;
            for ($i = 0, $v = $d[1]; $i < 6; $i++, $v += $y) {
                $probes[] = (($v & $mask) << 31) | $n;
            }
        }
        sort($probes);
        return $probes;
    }





    public static function filter(array $ids, int $bits): string
    {
        $words = array_fill(0, $bits >> 6, 0);
        $mask = ($bits - 1) & 0xFFFFFFFF;
        foreach ($ids as $id) {
            $d = unpack('N2', hash('xxh3', (string)$id, true));
            $y = $d[2] | 1;
            for ($i = 0, $v = $d[1]; $i < 6; $i++, $v += $y) {
                $r = $v & $mask;
                $words[$r >> 6] |= 1 << ($r & 63);
            }
        }
        $filter = '';
        foreach (array_chunk($words, 4096) as $chunk) {
            $filter .= pack('P*', ...$chunk);
        }
        return $filter;
    }






    public static function withColumn(string $rows, int $first, int $rowBytes, int $shard, string $filter): string
    {
        $n = intdiv(strlen($rows), $rowBytes);
        $bit = 1 << ($shard & 7);
        if (!isset(self::$columnBytes[$bit])) {
            for ($b = 0; $b < 256; $b++) {
                $eight = '';
                for ($k = 0; $k < 8; $k++) {
                    $eight .= ($b >> $k) & 1 ? chr($bit) : "\0";
                }
                self::$columnBytes[$bit][chr($b)] = $eight;
            }
        }

        $column = substr(strtr(substr($filter, $first >> 3, ($n + 7) >> 3), self::$columnBytes[$bit]), $first & 7, $n);
        $at = $shard >> 3;
        $column = substr(str_repeat("\0", $at) . chunk_split($column, 1, str_repeat("\0", $rowBytes - 1)), 0, $n * $rowBytes);
        $keep = str_repeat(str_repeat("\xFF", $at) . chr(0xFF ^ $bit) . str_repeat("\xFF", $rowBytes - $at - 1), $n);
        return ($rows & $keep) | $column;
    }


    public static function mayHold(string $filter, array $probes): bool
    {
        foreach ($probes as $r) {
            if ((ord($filter[$r >> 3]) & (1 << ($r & 7))) === 0) {
                return false;
            }
        }
        return true;
    }


    public static function size(int $n, int $min): int
    {
        $size = $min;
        while ($size < $n) {
            $size <<= 1;
        }
        return $size;
    }


    public static function pageRows(int $bits, int $width): int
    {
        return min($bits, max(1, intdiv(4096, $width >> 3)));
    }


    public static function seal(string $rows): string
    {
        return $rows . pack('V', crc32($rows));
    }


    public static function open(string $stored, int $length): ?string
    {
        if (strlen($stored) !== $length + 4) {
            return null;
        }
        $rows = substr($stored, 0, $length);
        return unpack('V', $stored, $length)[1] === crc32($rows) ? $rows : null;
    }






    public static function holders(array $rows): array
    {
        $and = null;
        foreach ($rows as $row) {
            $and = $and === null ? $row : $and & $row;
        }
        return self::setBits($and);
    }








    public static function holdersIn(string $body, int $bits, int $rb, string $id): array
    {
        $d = unpack('N2', hash('xxh3', $id, true));
        $x = $d[1];
        $y = $d[2] | 1;
        $mask = $bits - 1;
        $per = self::pageRows($bits, $rb << 3);
        $stored = $per * $rb + 4;
        $and = null;
        for ($i = 0; $i < 6; $i++, $x += $y) {
            $r = $x & $mask;
            $row = substr($body, intdiv($r, $per) * $stored + ($r % $per) * $rb, $rb);
            $and = $and === null ? $row : $and & $row;
            if (strspn($and, "\0") === $rb) {
                return [];
            }
        }
        return self::setBits($and);
    }


    private static function setBits(string $and): array
    {
        $shards = [];
        $length = strlen($and);
        for ($o = strspn($and, "\0"); $o < $length; $o += 1 + strspn($and, "\0", $o + 1)) {
            $byte = ord($and[$o]);
            for ($bit = 0; $bit < 8; $bit++) {
                if ($byte & (1 << $bit)) {
                    $shards[] = 8 * $o + $bit;
                }
            }
        }
        return $shards;
    }
}
}
namespace noneDB\Internal\Index\Spatial {

use function array_fill, array_is_list, array_keys, array_multisort, asort, count, is_array, is_finite,
is_numeric, is_string, ksort, log, pack;

use const SORT_NUMERIC;




final class GeoJson
{

    private $k;

    private $rt;

    private $geometry;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->geometry);
    }





    public function bind(): void
    {
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->geometry = null;
        $this->k = null;
        $this->rt = null;
    }












    public function validateGeoJSON($geometry): array
    {


        if (!is_array($geometry)) {
            return ['valid' => false, 'error' => 'Geometry must be an array', 'type' => null];
        }
        if (!isset($geometry['type'])) {
            return ['valid' => false, 'error' => 'Missing type property', 'type' => null];
        }

        $type = $geometry['type'];
        if (!is_string($type)) {
            return ['valid' => false, 'error' => 'Geometry type must be a string', 'type' => null];
        }


        if ($type === 'GeometryCollection') {
            return $this->validateGeometryCollection($geometry);
        }

        if (!isset($geometry['coordinates'])) {
            return ['valid' => false, 'error' => 'Missing coordinates property', 'type' => null];
        }

        $coords = $geometry['coordinates'];


        if (!is_array($coords)) {
            return ['valid' => false, 'error' => 'Coordinates must be an array', 'type' => null];
        }


        if ($type === 'Point') {
            return $this->validateGeoJSONPoint($coords);
        }
        if ($type === 'LineString') {
            return $this->validateGeoJSONLineString($coords);
        }
        if ($type === 'Polygon') {
            return $this->validateGeoJSONPolygon($coords);
        }
        if ($type === 'MultiPoint') {
            return $this->validateGeoJSONMultiPoint($coords);
        }
        if ($type === 'MultiLineString') {
            return $this->validateGeoJSONMultiLineString($coords);
        }
        if ($type === 'MultiPolygon') {
            return $this->validateGeoJSONMultiPolygon($coords);
        }
        return ['valid' => false, 'error' => "Unknown geometry type: $type", 'type' => null];
    }




    private static function isJsonList($value): bool
    {
        return is_array($value) && array_is_list($value);
    }




    private function validateGeoJSONPoint($coords): array
    {

        if (!is_array($coords) || count($coords) < 2) {
            return ['valid' => false, 'error' => 'Point must have at least 2 coordinates', 'type' => null];
        }
        if (!isset($coords[0], $coords[1]) || !is_numeric($coords[0]) || !is_numeric($coords[1])
            || is_string($coords[0]) || is_string($coords[1]) || !is_finite((float)$coords[0]) || !is_finite((float)$coords[1])) {
            return ['valid' => false, 'error' => 'Point coordinates must be finite numbers', 'type' => null];
        }
        $lon = (float)$coords[0];
        $lat = (float)$coords[1];
        if ($lon < -180 || $lon > 180) {
            return ['valid' => false, 'error' => 'Longitude must be between -180 and 180', 'type' => null];
        }
        if ($lat < -90 || $lat > 90) {
            return ['valid' => false, 'error' => 'Latitude must be between -90 and 90', 'type' => null];
        }
        return ['valid' => true, 'error' => null, 'type' => 'Point'];
    }




    private function validateGeoJSONLineString($coords): array
    {
        if (!self::isJsonList($coords) || count($coords) < 2) {
            return ['valid' => false, 'error' => 'LineString must have at least 2 positions', 'type' => null];
        }
        foreach ($coords as $i => $position) {
            $result = $this->validateGeoJSONPoint($position);
            if (!$result['valid']) {
                return ['valid' => false, 'error' => "Invalid position at index $i: " . $result['error'], 'type' => null];
            }
        }
        return ['valid' => true, 'error' => null, 'type' => 'LineString'];
    }





    private function validateGeoJSONPolygon($coords): array
    {
        if (!self::isJsonList($coords) || count($coords) < 1) {
            return ['valid' => false, 'error' => 'Polygon must have at least one ring', 'type' => null];
        }


        $failure = null;
        $holes = [];
        foreach ($coords as $ringIndex => $ring) {
            if (!self::isJsonList($ring) || count($ring) < 4) {
                $failure = "Ring $ringIndex must have at least 4 positions";
                break;
            }

            foreach ($ring as $i => $position) {
                $result = $this->validateGeoJSONPoint($position);
                if (!$result['valid']) {
                    $failure = "Invalid position at ring $ringIndex, index $i: " . $result['error'];
                    break 2;
                }
            }

            $first = $ring[0];
            $last = $ring[count($ring) - 1];
            if ((float)$first[0] != (float)$last[0] || (float)$first[1] != (float)$last[1]) {
                $failure = "Ring $ringIndex must be closed (first and last positions must be identical)";
                break;
            }
            if ($this->ringSelfIntersects($ring)) {
                $failure = "Ring $ringIndex must not intersect itself";
                break;
            }
            if ($ringIndex > 0) {
                $holes[$ringIndex] = $ring;
            }
        }
        if ($holes) {

            $points = [];
            $owner = [];
            foreach ($holes as $ringIndex => $ring) {
                foreach ($ring as $position) {
                    $points[] = $position;
                    $owner[] = $ringIndex;
                }
            }
            foreach ($this->locatePointsInRing($coords[0], $points) as $k => $where) {
                if ($where < 0) {
                    return ['valid' => false, 'error' => "Hole {$owner[$k]} must lie inside the outer ring", 'type' => null];
                }
            }
        }
        if ($failure !== null) {
            return ['valid' => false, 'error' => $failure, 'type' => null];
        }
        return ['valid' => true, 'error' => null, 'type' => 'Polygon'];
    }








    private function ringSelfIntersects(array $ring): bool
    {
        $n = count($ring) - 1;
        if ($n < 4) {
            return false;
        }
        $xs = [];
        $ys = [];
        foreach ($ring as $position) {
            $xs[] = (float)$position[0];
            $ys[] = (float)$position[1];
        }
        $budget = 16 * $n + 256;
        $minX = [];
        $maxX = [];
        for ($i = 0; $i < $n; $i++) {
            $a = $xs[$i];
            $b = $xs[$i + 1];
            $minX[$i] = $a < $b ? $a : $b;
            $maxX[$i] = $a < $b ? $b : $a;
        }
        asort($minX, SORT_NUMERIC);
        $active = [];
        $work = 0;
        foreach ($minX as $i => $from) {
            foreach ($active as $j => $to) {
                if ($to < $from) {
                    unset($active[$j]);
                    continue;
                }
                $d = $i > $j ? $i - $j : $j - $i;
                if ($d === 1 || $d === $n - 1) {
                    continue;
                }
                if (++$work > $budget) {
                    return $this->ringSelfIntersectsSweep($xs, $ys, $n);
                }
                if (self::segmentsMeet($xs[$i], $ys[$i], $xs[$i + 1], $ys[$i + 1], $xs[$j], $ys[$j], $xs[$j + 1], $ys[$j + 1])) {
                    return true;
                }
            }
            $active[$i] = $maxX[$i];
        }
        return false;
    }








    private function ringSelfIntersectsSweep(array $xs, array $ys, int $n): bool
    {
        [$lo, $hi, $ex, $ey, $ee] = self::sweepEvents($xs, $ys, $n);
        $tree = self::avlTree(array_fill(0, $n, 0));
        $cmp = self::sweepOrder($xs, $ys, $lo, $hi);
        $meet = function (int $a, int $b) use ($xs, $ys, $n): bool {
            if ($a < 0 || $b < 0) {
                return false;
            }
            $d = $a > $b ? $a - $b : $b - $a;
            if ($d === 1 || $d === $n - 1) {
                return false;
            }
            return self::segmentsMeet($xs[$a], $ys[$a], $xs[$a + 1], $ys[$a + 1], $xs[$b], $ys[$b], $xs[$b + 1], $ys[$b + 1]);
        };
        $count = count($ee);
        for ($k = 0; $k < $count;) {
            $px = $ex[$k];
            $py = $ey[$k];
            $edges = [];
            $starts = [];
            $ends = [];
            for (; $k < $count && $ex[$k] == $px && $ey[$k] == $py; $k++) {
                $edge = $ee[$k] >> 1;
                $edges[$edge] = true;
                if ($ee[$k] & 1) {
                    $ends[] = $edge;
                } else {
                    $starts[] = $edge;
                }
            }

            if (count($edges) !== 2) {
                return true;
            }
            [$e1, $e2] = array_keys($edges);
            $d = $e1 > $e2 ? $e1 - $e2 : $e2 - $e1;
            if ($d !== 1 && $d !== $n - 1) {
                return true;
            }
            foreach ($ends as $edge) {
                $tree['root'] = self::avlDelete($tree, $tree['root'], $edge, $cmp);
            }

            $below = -1;
            $above = -1;
            for ($node = $tree['root']; $node >= 0;) {
                $c = self::orient($xs[$lo[$node]], $ys[$lo[$node]], $xs[$hi[$node]], $ys[$hi[$node]], $px, $py);
                if ($c === 0) {
                    return true;
                }
                if ($c > 0) {
                    $below = $node;
                    $node = $tree['r'][$node];
                } else {
                    $above = $node;
                    $node = $tree['l'][$node];
                }
            }
            if (!$starts) {
                if ($meet($below, $above)) {
                    return true;
                }
                continue;
            }
            foreach ($starts as $edge) {
                $pred = -1;
                $succ = -1;
                $tree['root'] = self::avlInsert($tree, $tree['root'], $edge, $cmp, $pred, $succ);
                if ($meet($pred, $edge) || $meet($edge, $succ)) {
                    return true;
                }
            }
        }
        return false;
    }






    private static function sweepEvents(array $xs, array $ys, int $n): array
    {
        $lo = [];
        $hi = [];
        $ex = [];
        $ey = [];
        $ee = [];
        for ($i = 0; $i < $n; $i++) {
            $a = $i;
            $b = $i + 1;
            if ($xs[$b] < $xs[$a] || ($xs[$b] == $xs[$a] && $ys[$b] < $ys[$a])) {
                $a = $i + 1;
                $b = $i;
            }
            $lo[$i] = $a;
            $hi[$i] = $b;
            $ex[] = $xs[$a];
            $ey[] = $ys[$a];
            $ee[] = $i * 2;
            $ex[] = $xs[$b];
            $ey[] = $ys[$b];
            $ee[] = $i * 2 + 1;
        }
        array_multisort($ex, SORT_NUMERIC, $ey, SORT_NUMERIC, $ee);
        return [$lo, $hi, $ex, $ey, $ee];
    }






    private static function sweepOrder(array $xs, array $ys, array $lo, array $hi): \Closure
    {
        return function (int $s, int $t) use ($xs, $ys, $lo, $hi): int {
            $sx = $xs[$lo[$s]];
            $sy = $ys[$lo[$s]];
            $tx = $xs[$lo[$t]];
            $ty = $ys[$lo[$t]];
            if ($sx > $tx || ($sx == $tx && $sy > $ty)) {
                $c = self::orient($tx, $ty, $xs[$hi[$t]], $ys[$hi[$t]], $sx, $sy);
                if ($c === 0) {
                    $c = self::orient($tx, $ty, $xs[$hi[$t]], $ys[$hi[$t]], $xs[$hi[$s]], $ys[$hi[$s]]);
                }
            } elseif ($sx == $tx && $sy == $ty) {
                $c = self::orient($tx, $ty, $xs[$hi[$t]], $ys[$hi[$t]], $xs[$hi[$s]], $ys[$hi[$s]]);
            } else {
                $c = -self::orient($sx, $sy, $xs[$hi[$s]], $ys[$hi[$s]], $tx, $ty);
                if ($c === 0) {
                    $c = -self::orient($sx, $sy, $xs[$hi[$s]], $ys[$hi[$s]], $xs[$hi[$t]], $ys[$hi[$t]]);
                }
            }
            return $c !== 0 ? $c : ($s <=> $t);
        };
    }







    private function locatePointsInRing(array $ring, array $points): array
    {
        $xs = [];
        $ys = [];
        foreach ($ring as $position) {
            $xs[] = (float)$position[0];
            $ys[] = (float)$position[1];
        }
        $n = count($xs) - 1;
        $m = count($points);
        $budget = (int)(16 * ($n + $m) * log($n + $m + 2, 2));
        $out = [];
        if ($n < 4 || ($budget > 0 && $n * $m <= $budget)) {
            foreach ($points as $point) {
                $out[] = self::locatePointInRing((float)$point[0], (float)$point[1], $xs, $ys, $n);
            }
            return $out;
        }

        [$lo, $hi, $ex, $ey, $ee] = self::sweepEvents($xs, $ys, $n);
        $vertices = [];
        for ($i = 0; $i < $n; $i++) {
            $vertices[pack('dd', $xs[$i] == 0 ? 0.0 : $xs[$i], $ys[$i] == 0 ? 0.0 : $ys[$i])] = true;
        }
        $weights = [];
        for ($i = 0; $i < $n; $i++) {
            $weights[$i] = $lo[$i] === $i ? 1 : -1;
        }
        foreach ($points as $k => $point) {
            $x = (float)$point[0];
            $y = (float)$point[1];
            if (isset($vertices[pack('dd', $x == 0 ? 0.0 : $x, $y == 0 ? 0.0 : $y)])) {
                $out[$k] = 0;
                continue;
            }
            $out[$k] = -1;
            $ex[] = $x;
            $ey[] = $y;
            $ee[] = -1 - $k;
        }
        array_multisort($ex, SORT_NUMERIC, $ey, SORT_NUMERIC, $ee);
        $tree = self::avlTree($weights);
        $cmp = self::sweepOrder($xs, $ys, $lo, $hi);
        $count = count($ee);
        for ($k = 0; $k < $count;) {
            if ($ee[$k] < 0) {

                $x = $ex[$k];
                $y = $ey[$k];
                $winding = 0;
                for ($node = $tree['root']; $node >= 0;) {
                    $c = self::orient($xs[$lo[$node]], $ys[$lo[$node]], $xs[$hi[$node]], $ys[$hi[$node]], $x, $y);
                    if ($c === 0) {
                        $winding = null;
                        break;
                    }
                    if ($c > 0) {
                        $winding += $tree['s'][$tree['l'][$node]] + $weights[$node];
                        $node = $tree['r'][$node];
                    } else {
                        $node = $tree['l'][$node];
                    }
                }
                $out[-1 - $ee[$k]] = $winding === null ? 0 : ($winding !== 0 ? 1 : -1);
                $k++;
                continue;
            }

            $px = $ex[$k];
            $py = $ey[$k];
            $starts = [];
            for (; $k < $count && $ee[$k] >= 0 && $ex[$k] == $px && $ey[$k] == $py; $k++) {
                if ($ee[$k] & 1) {
                    $tree['root'] = self::avlDelete($tree, $tree['root'], $ee[$k] >> 1, $cmp);
                } else {
                    $starts[] = $ee[$k] >> 1;
                }
            }
            foreach ($starts as $edge) {
                $pred = -1;
                $succ = -1;
                $tree['root'] = self::avlInsert($tree, $tree['root'], $edge, $cmp, $pred, $succ);
            }
        }
        ksort($out);
        return $out;
    }




    private static function locatePointInRing(float $x, float $y, array $xs, array $ys, int $n): int
    {
        $winding = 0;
        for ($i = 0; $i < $n; $i++) {
            $x1 = $xs[$i];
            $y1 = $ys[$i];
            $x2 = $xs[$i + 1];
            $y2 = $ys[$i + 1];
            $o = null;
            if (($x1 < $x2 ? $x1 <= $x && $x <= $x2 : $x2 <= $x && $x <= $x1)
                && ($y1 < $y2 ? $y1 <= $y && $y <= $y2 : $y2 <= $y && $y <= $y1)) {
                $o = self::orient($x1, $y1, $x2, $y2, $x, $y);
                if ($o === 0) {
                    return 0;
                }
            }
            if ($y1 <= $y) {
                if ($y2 > $y && ($o ?? self::orient($x1, $y1, $x2, $y2, $x, $y)) > 0) {
                    $winding++;
                }
            } elseif ($y2 <= $y && ($o ?? self::orient($x1, $y1, $x2, $y2, $x, $y)) < 0) {
                $winding--;
            }
        }
        return $winding !== 0 ? 1 : -1;
    }




    private static function segmentsMeet(float $ax, float $ay, float $bx, float $by, float $cx, float $cy, float $dx, float $dy): bool
    {
        if (($ax < $bx ? $ax : $bx) > ($cx > $dx ? $cx : $dx) || ($cx < $dx ? $cx : $dx) > ($ax > $bx ? $ax : $bx)
            || ($ay < $by ? $ay : $by) > ($cy > $dy ? $cy : $dy) || ($cy < $dy ? $cy : $dy) > ($ay > $by ? $ay : $by)) {
            return false;
        }
        $o1 = self::orient($ax, $ay, $bx, $by, $cx, $cy);
        $o2 = self::orient($ax, $ay, $bx, $by, $dx, $dy);
        $o3 = self::orient($cx, $cy, $dx, $dy, $ax, $ay);
        $o4 = self::orient($cx, $cy, $dx, $dy, $bx, $by);
        if ($o1 * $o2 < 0 && $o3 * $o4 < 0) {
            return true;
        }

        return ($o1 === 0 && self::inBox($ax, $ay, $bx, $by, $cx, $cy)) || ($o2 === 0 && self::inBox($ax, $ay, $bx, $by, $dx, $dy))
            || ($o3 === 0 && self::inBox($cx, $cy, $dx, $dy, $ax, $ay)) || ($o4 === 0 && self::inBox($cx, $cy, $dx, $dy, $bx, $by));
    }

    private static function inBox(float $ax, float $ay, float $bx, float $by, float $px, float $py): bool
    {
        return ($ax < $bx ? $ax <= $px && $px <= $bx : $bx <= $px && $px <= $ax)
            && ($ay < $by ? $ay <= $py && $py <= $by : $by <= $py && $py <= $ay);
    }






    private static function orient(float $ax, float $ay, float $bx, float $by, float $cx, float $cy): int
    {
        $detLeft = ($ax - $cx) * ($by - $cy);
        $detRight = ($ay - $cy) * ($bx - $cx);
        $det = $detLeft - $detRight;
        if ($detLeft > 0.0) {
            if ($detRight <= 0.0) {
                return $det > 0.0 ? 1 : ($det < 0.0 ? -1 : 0);
            }
            $detSum = $detLeft + $detRight;
        } elseif ($detLeft < 0.0) {
            if ($detRight >= 0.0) {
                return $det > 0.0 ? 1 : ($det < 0.0 ? -1 : 0);
            }
            $detSum = -$detLeft - $detRight;
        } else {
            return $det > 0.0 ? 1 : ($det < 0.0 ? -1 : 0);
        }
        $bound = 3.3306690738754716e-16 * $detSum;
        if ($det >= $bound || -$det >= $bound) {
            return $det > 0.0 ? 1 : -1;
        }
        return self::orientExact($ax, $ay, $bx, $by, $cx, $cy);
    }





    private static function orientExact(float $ax, float $ay, float $bx, float $by, float $cx, float $cy): int
    {
        [$acx, $acxTail] = self::twoDiff($ax, $cx);
        [$bcy, $bcyTail] = self::twoDiff($by, $cy);
        [$acy, $acyTail] = self::twoDiff($ay, $cy);
        [$bcx, $bcxTail] = self::twoDiff($bx, $cx);
        $sum = [];
        foreach ([[$acx, $bcy, 1.0], [$acx, $bcyTail, 1.0], [$acxTail, $bcy, 1.0], [$acxTail, $bcyTail, 1.0],
                  [$acy, $bcx, -1.0], [$acy, $bcxTail, -1.0], [$acyTail, $bcx, -1.0], [$acyTail, $bcxTail, -1.0]] as [$p, $q, $sign]) {
            if ($p == 0.0 || $q == 0.0) {
                continue;
            }
            [$product, $error] = self::twoProduct($p, $q);
            $sum = self::growExpansion(self::growExpansion($sum, $sign * $product), $sign * $error);
        }
        for ($i = count($sum) - 1; $i >= 0; $i--) {
            if ($sum[$i] != 0.0) {
                return $sum[$i] > 0.0 ? 1 : -1;
            }
        }
        return 0;
    }


    private static function growExpansion(array $parts, float $b): array
    {
        if ($b == 0.0) {
            return $parts;
        }
        $out = [];
        $q = $b;
        foreach ($parts as $part) {
            [$q, $error] = self::twoSum($q, $part);
            if ($error != 0.0) {
                $out[] = $error;
            }
        }
        $out[] = $q;
        return $out;
    }


    private static function twoSum(float $a, float $b): array
    {
        $x = $a + $b;
        $bVirtual = $x - $a;
        $aVirtual = $x - $bVirtual;
        return [$x, ($a - $aVirtual) + ($b - $bVirtual)];
    }


    private static function twoDiff(float $a, float $b): array
    {
        $x = $a - $b;
        $bVirtual = $a - $x;
        $aVirtual = $x + $bVirtual;
        return [$x, ($a - $aVirtual) + ($bVirtual - $b)];
    }


    private static function twoProduct(float $a, float $b): array
    {
        $x = $a * $b;
        $c = 134217729.0 * $a;
        $aHigh = $c - ($c - $a);
        $aLow = $a - $aHigh;
        $c = 134217729.0 * $b;
        $bHigh = $c - ($c - $b);
        $bLow = $b - $bHigh;
        $error = (($x - $aHigh * $bHigh) - $aLow * $bHigh) - $aHigh * $bLow;
        return [$x, $aLow * $bLow - $error];
    }





    private static function avlTree(array $weights): array
    {
        return ['l' => [-1 => -1], 'r' => [-1 => -1], 'h' => [-1 => 0], 's' => [-1 => 0], 'w' => $weights, 'root' => -1];
    }


    private static function avlInsert(array &$t, int $x, int $node, \Closure $cmp, int &$pred, int &$succ): int
    {
        if ($x < 0) {
            $t['l'][$node] = -1;
            $t['r'][$node] = -1;
            $t['h'][$node] = 1;
            $t['s'][$node] = $t['w'][$node];
            return $node;
        }
        if ($cmp($node, $x) < 0) {
            $succ = $x;
            $t['l'][$x] = self::avlInsert($t, $t['l'][$x], $node, $cmp, $pred, $succ);
        } else {
            $pred = $x;
            $t['r'][$x] = self::avlInsert($t, $t['r'][$x], $node, $cmp, $pred, $succ);
        }
        return self::avlBalance($t, $x);
    }


    private static function avlDelete(array &$t, int $x, int $node, \Closure $cmp): int
    {
        if ($x < 0) {
            return -1;
        }
        if ($x !== $node) {
            if ($cmp($node, $x) < 0) {
                $t['l'][$x] = self::avlDelete($t, $t['l'][$x], $node, $cmp);
            } else {
                $t['r'][$x] = self::avlDelete($t, $t['r'][$x], $node, $cmp);
            }
            return self::avlBalance($t, $x);
        }
        $left = $t['l'][$x];
        $right = $t['r'][$x];
        if ($left < 0) {
            return $right;
        }
        if ($right < 0) {
            return $left;
        }
        $next = $right;
        while ($t['l'][$next] >= 0) {
            $next = $t['l'][$next];
        }
        $t['r'][$next] = self::avlDeleteMin($t, $right);
        $t['l'][$next] = $left;
        return self::avlBalance($t, $next);
    }

    private static function avlDeleteMin(array &$t, int $x): int
    {
        if ($t['l'][$x] < 0) {
            return $t['r'][$x];
        }
        $t['l'][$x] = self::avlDeleteMin($t, $t['l'][$x]);
        return self::avlBalance($t, $x);
    }

    private static function avlBalance(array &$t, int $x): int
    {
        self::avlUpdate($t, $x);
        $left = $t['l'][$x];
        $right = $t['r'][$x];
        $diff = $t['h'][$left] - $t['h'][$right];
        if ($diff > 1) {
            if ($t['h'][$t['l'][$left]] < $t['h'][$t['r'][$left]]) {
                $t['l'][$x] = self::avlRotate($t, $left, true);
            }
            return self::avlRotate($t, $x, false);
        }
        if ($diff < -1) {
            if ($t['h'][$t['r'][$right]] < $t['h'][$t['l'][$right]]) {
                $t['r'][$x] = self::avlRotate($t, $right, false);
            }
            return self::avlRotate($t, $x, true);
        }
        return $x;
    }


    private static function avlRotate(array &$t, int $x, bool $left): int
    {
        if ($left) {
            $y = $t['r'][$x];
            $t['r'][$x] = $t['l'][$y];
            $t['l'][$y] = $x;
        } else {
            $y = $t['l'][$x];
            $t['l'][$x] = $t['r'][$y];
            $t['r'][$y] = $x;
        }
        self::avlUpdate($t, $x);
        self::avlUpdate($t, $y);
        return $y;
    }

    private static function avlUpdate(array &$t, int $x): void
    {
        $left = $t['l'][$x];
        $right = $t['r'][$x];
        $t['h'][$x] = ($t['h'][$left] > $t['h'][$right] ? $t['h'][$left] : $t['h'][$right]) + 1;
        $t['s'][$x] = $t['s'][$left] + $t['s'][$right] + $t['w'][$x];
    }




    public function pointOnRing(float $lon, float $lat, array $ring): bool
    {
        $n = count($ring);
        for ($i = 0; $i < $n - 1; $i++) {
            if ($this->geometry->crossProductDirection($ring[$i], $ring[$i + 1], [$lon, $lat]) == 0
                && $this->geometry->onSegment($ring[$i], $ring[$i + 1], [$lon, $lat])) {
                return true;
            }
        }
        return false;
    }




    private function validateGeoJSONMultiPoint($coords): array
    {
        if (!self::isJsonList($coords) || count($coords) < 1) {
            return ['valid' => false, 'error' => 'MultiPoint must have at least one point', 'type' => null];
        }
        foreach ($coords as $i => $position) {
            $result = $this->validateGeoJSONPoint($position);
            if (!$result['valid']) {
                return ['valid' => false, 'error' => "Invalid point at index $i: " . $result['error'], 'type' => null];
            }
        }
        return ['valid' => true, 'error' => null, 'type' => 'MultiPoint'];
    }




    private function validateGeoJSONMultiLineString($coords): array
    {
        if (!self::isJsonList($coords) || count($coords) < 1) {
            return ['valid' => false, 'error' => 'MultiLineString must have at least one linestring', 'type' => null];
        }
        foreach ($coords as $i => $lineString) {
            $result = $this->validateGeoJSONLineString($lineString);
            if (!$result['valid']) {
                return ['valid' => false, 'error' => "Invalid linestring at index $i: " . $result['error'], 'type' => null];
            }
        }
        return ['valid' => true, 'error' => null, 'type' => 'MultiLineString'];
    }




    private function validateGeoJSONMultiPolygon($coords): array
    {
        if (!self::isJsonList($coords) || count($coords) < 1) {
            return ['valid' => false, 'error' => 'MultiPolygon must have at least one polygon', 'type' => null];
        }
        foreach ($coords as $i => $polygon) {
            $result = $this->validateGeoJSONPolygon($polygon);
            if (!$result['valid']) {
                return ['valid' => false, 'error' => "Invalid polygon at index $i: " . $result['error'], 'type' => null];
            }
        }
        return ['valid' => true, 'error' => null, 'type' => 'MultiPolygon'];
    }




    private function validateGeometryCollection(array $geometry): array
    {
        if (!isset($geometry['geometries']) || !self::isJsonList($geometry['geometries'])) {
            return ['valid' => false, 'error' => 'GeometryCollection must have geometries array', 'type' => null];
        }
        foreach ($geometry['geometries'] as $i => $geom) {
            if (!is_array($geom)) {
                return ['valid' => false, 'error' => "Invalid geometry at index $i: must be an object", 'type' => null];
            }
            $result = $this->validateGeoJSON($geom);
            if (!$result['valid']) {
                return ['valid' => false, 'error' => "Invalid geometry at index $i: " . $result['error'], 'type' => null];
            }
        }
        return ['valid' => true, 'error' => null, 'type' => 'GeometryCollection'];
    }
}
}
namespace noneDB\Internal\Index\Spatial {

use function array_merge, atan2, cos, count, deg2rad, max, min, sin, sqrt;




final class Geometry
{




    public function bind(): void
    {
    }




    public function unbind(): void
    {
    }











    public function calculateMBR(array $geometry): ?array
    {
        $type = $geometry['type'] ?? '';
        $coords = $geometry['coordinates'] ?? [];

        switch ($type) {
            case 'Point':
                return [$coords[0], $coords[1], $coords[0], $coords[1]];

            case 'LineString':
            case 'MultiPoint':
                return $this->mbrFromPoints($coords);

            case 'Polygon':

                return $this->mbrFromPoints($coords[0]);

            case 'MultiLineString':
                $allPoints = [];
                foreach ($coords as $lineString) {
                    $allPoints = array_merge($allPoints, $lineString);
                }
                return $this->mbrFromPoints($allPoints);

            case 'MultiPolygon':
                $allPoints = [];
                foreach ($coords as $polygon) {
                    $allPoints = array_merge($allPoints, $polygon[0]);
                }
                return $this->mbrFromPoints($allPoints);

            case 'GeometryCollection':
                $mbr = null;
                foreach ($geometry['geometries'] as $geom) {
                    $geomMBR = $this->calculateMBR($geom);
                    if ($geomMBR !== null) {
                        $mbr = $mbr === null ? $geomMBR : $this->mbrUnion($mbr, $geomMBR);
                    }
                }
                return $mbr;

            default:
                return null;
        }
    }






    public function mbrFromPoints(array $points): ?array
    {
        if (empty($points)) {
            return null;
        }

        $minLon = $maxLon = $points[0][0];
        $minLat = $maxLat = $points[0][1];

        foreach ($points as $point) {
            $minLon = min($minLon, $point[0]);
            $maxLon = max($maxLon, $point[0]);
            $minLat = min($minLat, $point[1]);
            $maxLat = max($maxLat, $point[1]);
        }

        return [$minLon, $minLat, $maxLon, $maxLat];
    }







    private function mbrUnion(array $mbr1, array $mbr2): array
    {
        return [
            min($mbr1[0], $mbr2[0]),
            min($mbr1[1], $mbr2[1]),
            max($mbr1[2], $mbr2[2]),
            max($mbr1[3], $mbr2[3])
        ];
    }







    public function mbrOverlaps(array $mbr1, array $mbr2): bool
    {

        if ($mbr1[2] < $mbr2[0] || $mbr2[2] < $mbr1[0]) {
            return false;
        }
        if ($mbr1[3] < $mbr2[1] || $mbr2[3] < $mbr1[1]) {
            return false;
        }
        return true;
    }










    public function haversineDistance(float $lon1, float $lat1, float $lon2, float $lat2): float
    {
        $earthRadius = 6371000.0;

        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);

        $a = sin($latDelta / 2) * sin($latDelta / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($lonDelta / 2) * sin($lonDelta / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }










    public function pointInPolygon(float $lon, float $lat, array $polygon): bool
    {

        $coords = isset($polygon['coordinates']) ? $polygon['coordinates'] : $polygon;


        if (!$this->pointInRing($lon, $lat, $coords[0])) {
            return false;
        }


        for ($i = 1; $i < count($coords); $i++) {
            if ($this->pointInRing($lon, $lat, $coords[$i])) {
                return false;
            }
        }

        return true;
    }




    public function pointInRing(float $lon, float $lat, array $ring): bool
    {
        $windingNumber = 0;
        $n = count($ring);

        for ($i = 0; $i < $n - 1; $i++) {
            $x1 = $ring[$i][0];
            $y1 = $ring[$i][1];
            $x2 = $ring[$i + 1][0];
            $y2 = $ring[$i + 1][1];

            if ($y1 <= $lat) {
                if ($y2 > $lat) {

                    if ($this->isLeftOfLine($x1, $y1, $x2, $y2, $lon, $lat) > 0) {
                        $windingNumber++;
                    }
                }
            } else {
                if ($y2 <= $lat) {

                    if ($this->isLeftOfLine($x1, $y1, $x2, $y2, $lon, $lat) < 0) {
                        $windingNumber--;
                    }
                }
            }
        }

        return $windingNumber !== 0;
    }





    private function isLeftOfLine(float $x1, float $y1, float $x2, float $y2, float $px, float $py): float
    {
        return (($x2 - $x1) * ($py - $y1)) - (($px - $x1) * ($y2 - $y1));
    }




    public function crossProductDirection(array $p1, array $p2, array $p3): float
    {
        return ($p3[0] - $p1[0]) * ($p2[1] - $p1[1]) - ($p2[0] - $p1[0]) * ($p3[1] - $p1[1]);
    }




    public function onSegment(array $p1, array $p2, array $p): bool
    {
        return min($p1[0], $p2[0]) <= $p[0] && $p[0] <= max($p1[0], $p2[0]) &&
               min($p1[1], $p2[1]) <= $p[1] && $p[1] <= max($p1[1], $p2[1]);
    }
}
}
namespace noneDB\Internal\Index\Spatial {

use function array_chunk, array_key_exists, array_map, array_merge, array_multisort, array_pop, array_search, array_slice,
array_values, ceil, count, crc32, floor, in_array, intdiv, is_array, is_int, json_decode, ksort, max, min, pack, sqrt,
strlen, strpos, substr, unpack;

use const INF, SORT_NUMERIC;




final class RTree
{

    private $k;

    private $rt;

    private $globalSpatialIndexCache;
    private $rtreeNodeSize;
    private $spatialIndexCache;
    private $cacheGrew;
    private $cacheTick;
    private $cacheTouch;
    private $lockRegistry;
    private $metrics;
    private $multiLock;
    private $noWrites;
    private $cache;
    private $checkpoints;
    private $fieldIndex;
    private $geoJson;
    private $geometry;
    private $globalFieldIndex;
    private $io;
    private $layout;
    private $locks;
    private $records;
    private $secondary;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->fieldIndex, $this->geoJson, $this->geometry, $this->globalFieldIndex, $this->io, $this->layout, $this->locks, $this->records, $this->secondary, $this->segments);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->globalSpatialIndexCache = &$k->globalSpatialIndexCache;
        $this->rtreeNodeSize = &$k->rtreeNodeSize;
        $this->spatialIndexCache = &$k->spatialIndexCache;
        $this->cacheGrew = &$rt->cacheGrew;
        $this->cacheTick = &$rt->cacheTick;
        $this->cacheTouch = &$rt->cacheTouch;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->metrics = &$rt->metrics;
        $this->multiLock = &$rt->multiLock;
        $this->noWrites = &$rt->noWrites;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->checkpoints = null;
        $this->fieldIndex = null;
        $this->geoJson = null;
        $this->geometry = null;
        $this->globalFieldIndex = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->secondary = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }





    public function getSpatialIndexPath(string $dbname, string $field, ?int $shardId = null): string
    {
        return $this->secondary->secondaryPath($dbname, 'rx', $field, $shardId);
    }

    public function getGlobalSpatialIndexPath(string $dbname, string $field): string
    {
        return $this->secondary->secondaryPath($dbname, 'grx', $field);
    }




    private function quantizedMBR(array $geometry): ?array
    {
        $mbr = $this->geometry->calculateMBR($geometry);
        return $mbr === null ? null : $this->quantizeBox($mbr);
    }




    private function quantizeBox(array $box): array
    {
        $minX = max(-180.0, min(180.0, (float)$box[0]));
        $minY = max(-90.0, min(90.0, (float)$box[1]));
        $maxX = max(-180.0, min(180.0, (float)$box[2]));
        $maxY = max(-90.0, min(90.0, (float)$box[3]));
        return [(int)floor($minX * self::RTREE_SCALE), (int)floor($minY * self::RTREE_SCALE),
            (int)ceil($maxX * self::RTREE_SCALE), (int)ceil($maxY * self::RTREE_SCALE)];
    }

    private static function boxUnion(?array $a, array $b): array
    {
        if ($a === null) {
            return $b;
        }
        return [$a[0] < $b[0] ? $a[0] : $b[0], $a[1] < $b[1] ? $a[1] : $b[1], $a[2] > $b[2] ? $a[2] : $b[2], $a[3] > $b[3] ? $a[3] : $b[3]];
    }

    private static function boxOverlaps(?array $a, array $b): bool
    {
        return $a !== null && $a[0] <= $b[2] && $b[0] <= $a[2] && $a[1] <= $b[3] && $b[1] <= $a[3];
    }

    private static function isBox($box): bool
    {
        return is_int($box[0] ?? null) && is_int($box[1] ?? null) && is_int($box[2] ?? null) && is_int($box[3] ?? null);
    }

    private static function boxArea(array $a): float
    {
        return ((float)$a[2] - $a[0]) * ((float)$a[3] - $a[1]);
    }

    public function newRTree(string $field, int $nodeSize): array
    {
        return ['kind' => 'rx', 'field' => $field, 'ns' => $nodeSize, 's' => 0, 'ck' => -1, 'e' => null, 'bytes' => 0,
            'nodes' => [0 => [0, null, []]], 'root' => 0, 'next' => 1, 'mk' => -1, 'cnt' => 0, 'leafOf' => null, 'parent' => null];
    }







    private function rtreeBulkLoad(array &$tree, array $ids, array $minX, array $minY, array $maxX, array $maxY): void
    {
        $capacity = max(2, intdiv($tree['ns'] * 3, 4));
        $tree['nodes'] = [];
        $tree['next'] = 0;
        $tree['cnt'] = count($ids);
        $tree['leafOf'] = null;
        $tree['parent'] = null;
        if (empty($ids)) {
            $tree['nodes'][0] = [0, null, []];
            $tree['root'] = 0;
            $tree['next'] = 1;
            return;
        }
        for ($level = 0; ; $level++) {
            $count = count($ids);
            $perSlice = (int)ceil(sqrt((int)ceil($count / $capacity))) * $capacity;

            $center = [];
            for ($i = 0; $i < $count; $i++) {
                $center[] = $minX[$i] + $maxX[$i];
            }
            array_multisort($center, SORT_NUMERIC, $ids, SORT_NUMERIC, $minX, $minY, $maxX, $maxY);
            $center = null;
            $up = [[], [], [], [], []];
            for ($i = 0; $i < $count; $i += $perSlice) {

                $sIds = array_slice($ids, $i, $perSlice);
                $sMinX = array_slice($minX, $i, $perSlice);
                $sMinY = array_slice($minY, $i, $perSlice);
                $sMaxX = array_slice($maxX, $i, $perSlice);
                $sMaxY = array_slice($maxY, $i, $perSlice);
                $m = count($sIds);
                $center = [];
                for ($j = 0; $j < $m; $j++) {
                    $center[] = $sMinY[$j] + $sMaxY[$j];
                }
                array_multisort($center, SORT_NUMERIC, $sIds, SORT_NUMERIC, $sMinX, $sMinY, $sMaxX, $sMaxY);
                for ($j = 0; $j < $m; $j += $capacity) {
                    $id = $tree['next']++;
                    $box = [$sMinX[$j], $sMinY[$j], $sMaxX[$j], $sMaxY[$j]];
                    $payload = [];
                    for ($k = $j, $end = min($m, $j + $capacity); $k < $end; $k++) {
                        $box = [min($box[0], $sMinX[$k]), min($box[1], $sMinY[$k]), max($box[2], $sMaxX[$k]), max($box[3], $sMaxY[$k])];
                        $payload[] = $level === 0 ? [$sIds[$k], $sMinX[$k], $sMinY[$k], $sMaxX[$k], $sMaxY[$k]] : $sIds[$k];
                    }
                    $tree['nodes'][$id] = [$level, $box, $payload];
                    $up[0][] = $id;
                    $up[1][] = $box[0];
                    $up[2][] = $box[1];
                    $up[3][] = $box[2];
                    $up[4][] = $box[3];
                }
            }
            if (count($up[0]) === 1) {
                $tree['root'] = $up[0][0];
                return;
            }
            [$ids, $minX, $minY, $maxX, $maxY] = $up;
        }
    }




    public function rtreeMaps(array &$tree): void
    {
        if ($tree['parent'] !== null) {
            return;
        }
        $parent = [];
        $leafOf = [];
        foreach ($tree['nodes'] as $id => $node) {
            if ($node[0] === 0) {
                foreach ($node[2] as $entry) {
                    $leafOf[$entry[0]] = $id;
                }
            } else {
                foreach ($node[2] as $child) {
                    $parent[$child] = $id;
                }
            }
        }
        $tree['parent'] = $parent;
        $tree['leafOf'] = $leafOf;
    }





    private function rtreeInsert(array &$tree, int $key, array $box): void
    {
        if ($key <= $tree['mk']) {
            $this->rtreeRemove($tree, $key);
        } else {
            $tree['mk'] = $key;
        }
        $path = [];
        $id = $tree['root'];
        while ($tree['nodes'][$id][0] > 0) {
            $best = null;
            $bestGrowth = INF;
            $bestArea = INF;
            foreach ($tree['nodes'][$id][2] as $child) {
                $childBox = $tree['nodes'][$child][1];
                if ($childBox === null) {
                    $best = $best ?? $child;
                    continue;
                }
                $area = self::boxArea($childBox);
                $growth = self::boxArea(self::boxUnion($childBox, $box)) - $area;
                if ($growth < $bestGrowth || ($growth == $bestGrowth && $area < $bestArea)) {
                    $best = $child;
                    $bestGrowth = $growth;
                    $bestArea = $area;
                }
            }
            if ($best === null) {
                $tree['nodes'][$id] = [0, null, []];
                break;
            }
            $path[] = $id;
            $id = $best;
        }
        $tree['nodes'][$id][2][] = [$key, $box[0], $box[1], $box[2], $box[3]];
        if ($tree['leafOf'] !== null) {
            $tree['leafOf'][$key] = $id;
        }
        $tree['cnt']++;

        for ($node = $id, $i = count($path); ; $node = $path[--$i]) {
            $old = $tree['nodes'][$node][1];
            $new = self::boxUnion($old, $box);
            if ($old === $new) {
                break;
            }
            $tree['nodes'][$node][1] = $new;
            if ($i === 0) {
                break;
            }
        }
        if (count($tree['nodes'][$id][2]) > $tree['ns']) {
            $this->rtreeSplit($tree, $id, $path);
        }
    }

    private function rtreeBoxOf(array $tree, int $level, $item): ?array
    {
        return $level === 0 ? [$item[1], $item[2], $item[3], $item[4]] : $tree['nodes'][$item][1];
    }





    private function rtreeSplit(array &$tree, int $id, array $path): void
    {
        [$level, , $items] = $tree['nodes'][$id];
        $n = count($items);
        $boxes = [];
        foreach ($items as $i => $item) {
            $boxes[$i] = $this->rtreeBoxOf($tree, $level, $item) ?? [0, 0, 0, 0];
        }

        $best = null;
        foreach ([0, 1] as $axis) {
            $lowHigh = 0;
            $highLow = 0;
            $min = INF;
            $max = -INF;
            foreach ($boxes as $i => $b) {
                if ($b[$axis] > $boxes[$lowHigh][$axis]) {
                    $lowHigh = $i;
                }
                if ($b[$axis + 2] < $boxes[$highLow][$axis + 2]) {
                    $highLow = $i;
                }
                $min = min($min, $b[$axis]);
                $max = max($max, $b[$axis + 2]);
            }
            $width = $max - $min;
            $separation = $width > 0 ? ($boxes[$lowHigh][$axis] - $boxes[$highLow][$axis + 2]) / $width : 0;
            if ($best === null || $separation > $best[0]) {
                $best = [$separation, $lowHigh, $highLow];
            }
        }
        [, $seed1, $seed2] = $best;
        if ($seed1 === $seed2) {
            $seed2 = ($seed1 + 1) % $n;
        }
        $groups = [[$items[$seed1]], [$items[$seed2]]];
        $groupBoxes = [$boxes[$seed1], $boxes[$seed2]];
        $minFill = max(1, (int)($tree['ns'] * 0.4));
        $left = $n - 2;
        foreach ($items as $i => $item) {
            if ($i === $seed1 || $i === $seed2) {
                continue;
            }
            if (count($groups[0]) + $left <= $minFill) {
                $g = 0;
            } elseif (count($groups[1]) + $left <= $minFill) {
                $g = 1;
            } else {
                $grow0 = self::boxArea(self::boxUnion($groupBoxes[0], $boxes[$i])) - self::boxArea($groupBoxes[0]);
                $grow1 = self::boxArea(self::boxUnion($groupBoxes[1], $boxes[$i])) - self::boxArea($groupBoxes[1]);
                $g = $grow0 < $grow1 || ($grow0 == $grow1 && count($groups[0]) <= count($groups[1])) ? 0 : 1;
            }
            $groups[$g][] = $item;
            $groupBoxes[$g] = self::boxUnion($groupBoxes[$g], $boxes[$i]);
            $left--;
        }
        $newId = $tree['next']++;
        $tree['nodes'][$id] = [$level, $groupBoxes[0], $groups[0]];
        $tree['nodes'][$newId] = [$level, $groupBoxes[1], $groups[1]];
        if ($tree['parent'] !== null) {
            foreach ($groups[1] as $item) {
                if ($level === 0) {
                    $tree['leafOf'][$item[0]] = $newId;
                } else {
                    $tree['parent'][$item] = $newId;
                }
            }
        }
        if (empty($path)) {
            $rootId = $tree['next']++;
            $tree['nodes'][$rootId] = [$level + 1, self::boxUnion($groupBoxes[0], $groupBoxes[1]), [$id, $newId]];
            $tree['root'] = $rootId;
            if ($tree['parent'] !== null) {
                $tree['parent'][$id] = $rootId;
                $tree['parent'][$newId] = $rootId;
            }
            return;
        }
        $parentId = array_pop($path);
        $tree['nodes'][$parentId][2][] = $newId;
        if ($tree['parent'] !== null) {
            $tree['parent'][$newId] = $parentId;
        }
        if (count($tree['nodes'][$parentId][2]) > $tree['ns']) {
            $this->rtreeSplit($tree, $parentId, $path);
        }
    }





    private function rtreeRemove(array &$tree, int $key): bool
    {
        $this->rtreeMaps($tree);
        if (!isset($tree['leafOf'][$key])) {
            return false;
        }
        $id = $tree['leafOf'][$key];
        unset($tree['leafOf'][$key]);
        $entries = $tree['nodes'][$id][2];
        foreach ($entries as $i => $entry) {
            if ($entry[0] === $key) {
                unset($entries[$i]);
                break;
            }
        }
        $tree['nodes'][$id][2] = array_values($entries);
        $tree['cnt']--;

        while ($id !== $tree['root'] && empty($tree['nodes'][$id][2])) {
            $parentId = $tree['parent'][$id];
            $children = $tree['nodes'][$parentId][2];
            $at = array_search($id, $children, true);
            if ($at !== false) {
                unset($children[$at]);
            }
            $tree['nodes'][$parentId][2] = array_values($children);
            unset($tree['nodes'][$id], $tree['parent'][$id]);
            $id = $parentId;
        }

        while (true) {
            [$level, $old, $items] = $tree['nodes'][$id];
            $box = null;
            foreach ($items as $item) {
                $itemBox = $this->rtreeBoxOf($tree, $level, $item);
                if ($itemBox !== null) {
                    $box = self::boxUnion($box, $itemBox);
                }
            }
            if ($box === $old) {
                break;
            }
            $tree['nodes'][$id][1] = $box;
            if (!isset($tree['parent'][$id])) {
                break;
            }
            $id = $tree['parent'][$id];
        }

        while (true) {
            [$level, , $items] = $tree['nodes'][$tree['root']];
            if ($level === 0) {
                break;
            }
            if (empty($items)) {
                $tree['nodes'][$tree['root']] = [0, null, []];
                break;
            }
            if (count($items) > 1) {
                break;
            }
            $child = $items[0];
            unset($tree['nodes'][$tree['root']]);
            $tree['root'] = $child;
            unset($tree['parent'][$child]);
        }
        return true;
    }




    private function rtreeSearch(array $tree, array $boxes): array
    {
        $found = [];
        $stack = [$tree['root']];
        while (!empty($stack)) {
            $id = array_pop($stack);
            [$level, $nodeBox, $items] = $tree['nodes'][$id];
            if ($nodeBox === null) {
                continue;
            }
            $hit = false;
            foreach ($boxes as $box) {
                if (self::boxOverlaps($nodeBox, $box)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                continue;
            }
            foreach ($items as $item) {
                if ($level > 0) {
                    $stack[] = $item;
                    continue;
                }
                foreach ($boxes as $box) {
                    if ($item[1] <= $box[2] && $box[0] <= $item[3] && $item[2] <= $box[3] && $box[1] <= $item[4]) {
                        $found[$item[0]] = $item[0];
                        break;
                    }
                }
            }
        }
        return array_values($found);
    }




    private function rtreeApply(array &$tree, int $key, ?array $record): void
    {
        $geometry = $record === null ? null : ($record[$tree['field']] ?? null);
        $box = is_array($geometry) && $this->geoJson->validateGeoJSON($geometry)['valid'] ? $this->quantizedMBR($geometry) : null;
        if ($box === null) {
            if ($key <= $tree['mk']) {
                $this->rtreeRemove($tree, $key);
            } elseif ($key > $tree['mk']) {
                $tree['mk'] = $key;
            }
            return;
        }
        $this->rtreeInsert($tree, $key, $box);
    }




    public function buildSegmentSpatialIndex(string $dbname, string $field, ?int $shardId, array $options = []): array
    {
        $key = $this->secondary->keyIndexWithEpoch($dbname, $shardId);
        $nodeSize = isset($options['nodeSize']) && (int)$options['nodeSize'] >= 4 ? (int)$options['nodeSize'] : $this->rtreeNodeSize;
        $tree = $this->newRTree($field, $nodeSize);
        $columns = [[], [], [], [], []];
        foreach ($this->records->eachSegmentBatch($dbname, $shardId) as $batch) {
            foreach ($batch as $k => $record) {
                $geometry = $record[$field] ?? null;
                if (is_array($geometry) && $this->geoJson->validateGeoJSON($geometry)['valid']) {
                    $box = $this->quantizedMBR($geometry);
                    if ($box !== null) {
                        $columns[0][] = (int)$k;
                        $columns[1][] = $box[0];
                        $columns[2][] = $box[1];
                        $columns[3][] = $box[2];
                        $columns[4][] = $box[3];
                    }
                }
            }
        }
        $this->rtreeBulkLoad($tree, ...$columns);
        $tree['mk'] = $key === null ? -1 : \noneDB\Internal\Storage\KeyIndex::maxKey($key);
        $tree['s'] = $key === null ? 0 : (int)$key['s'];
        $tree['e'] = $key === null ? null : $key['e'];
        return $tree;
    }





    private function readSpatialIndex(string $dbname, string $field, ?int $shardId = null): ?array
    {
        $key = $this->secondary->currentKeyIndex($dbname, $shardId);
        if ($key === null) {
            return null;
        }
        $path = $this->getSpatialIndexPath($dbname, $field, $shardId);
        $this->cacheTouch[$path] = ++$this->cacheTick;
        if (isset($this->spatialIndexCache[$path])) {
            $tree = $this->spatialIndexCache[$path];
            if ($tree['e'] !== null && $tree['e'] === $key['e'] && $tree['s'] <= (int)$key['s']) {
                $this->metrics['hits']++;
                if ($tree['s'] < (int)$key['s']) {
                    unset($this->spatialIndexCache[$path], $tree['due']);
                    $this->replaySpatialIndex($dbname, $shardId, $tree, (int)$key['s']);
                    $this->spatialIndexCache[$path] = $tree;
                    if ($this->secondary->maybeSecondaryReaderCheckpoint($dbname, $shardId, 'rx', $field, $tree)) {
                        $this->spatialIndexCache[$path]['due'] = true;
                    }
                } elseif (isset($tree['due']) && $this->noWrites === 0 && $this->multiLock === 0) {
                    unset($tree['due'], $this->spatialIndexCache[$path]['due']);
                    if ($this->secondary->maybeSecondaryReaderCheckpoint($dbname, $shardId, 'rx', $field, $tree)) {
                        $this->spatialIndexCache[$path]['due'] = true;
                    }
                }
                return $this->spatialIndexCache[$path];
            }
            unset($this->spatialIndexCache[$path]);
        }
        $this->metrics['misses']++;
        $file = $this->secondary->readSecondaryFile($path);
        if ($file === null || !$this->secondary->secondaryFits($dbname, $shardId, $file[0], 'rx', $field)) {
            return null;
        }
        $tree = $this->treeOf($field, $file[0], $file[1]);
        if ($tree === null) {
            return null;
        }
        $this->replaySpatialIndex($dbname, $shardId, $tree, (int)$key['s']);
        $this->spatialIndexCache[$path] = $tree;
        $this->cacheGrew = true;
        if ($this->secondary->maybeSecondaryReaderCheckpoint($dbname, $shardId, 'rx', $field, $tree)) {
            $this->spatialIndexCache[$path]['due'] = true;
        }
        return $this->spatialIndexCache[$path];
    }

    public function replaySpatialIndex(string $dbname, ?int $shardId, array &$tree, int $to): void
    {
        foreach ($this->secondary->segmentTail($dbname, $shardId, $tree['s'], $to) as [$k, $record]) {
            $this->rtreeApply($tree, (int)$k, $record);
        }
        $tree['s'] = $to;
    }




    public function writeSpatialIndex(string $dbname, string $field, array &$tree, ?int $shardId = null): bool
    {
        if ($tree['e'] === null) {
            return false;
        }
        $path = $this->getSpatialIndexPath($dbname, $field, $shardId);
        $crc = $this->checkpoints->segmentCrc($this->segments->segDataPath($dbname, $shardId), (int)$tree['s']);
        if ($crc === null) {
            return false;
        }

        $nodes = [];
        $entries = '';
        foreach ($tree['nodes'] as $id => $node) {
            if ($node[0] === 0) {
                $entries .= pack('P*', ...array_merge(...$node[2]));
                $node[2] = count($node[2]);
            }
            $nodes[(string)$id] = $node;
        }
        $body = $this->io->encodeJson($nodes);
        if ($body === false) {
            return false;
        }
        $body .= "\n" . $entries;
        $rootBox = $tree['nodes'][$tree['root']][1];
        $this->secondary->writeSecondaryFile($dbname, $path, ['kind' => 'rx', 'v' => 1, 'field' => $field, 'q' => self::RTREE_SCALE, 'ns' => $tree['ns'],
            's' => (int)$tree['s'], 'e' => $tree['e'], 'h' => $crc, 'mk' => $tree['mk'], 'cnt' => $tree['cnt'],
            'root' => $tree['root'], 'next' => $tree['next'], 'mbr' => $rootBox, 'bc' => crc32($body)], $body);
        $tree['ck'] = (int)$tree['s'];
        $tree['bytes'] = strlen($body);
        $this->spatialIndexCache[$path] = $tree;
        $this->cacheGrew = true;
        return true;
    }







    public function treeOf(string $field, array $header, string $body): ?array
    {
        [$root, $next, $size] = [$header['root'] ?? null, $header['next'] ?? null, $header['ns'] ?? null];
        if (($header['v'] ?? null) !== 1 || ($header['bc'] ?? null) !== crc32($body) || !is_int($root) || !is_int($next) || !is_int($size) || $size < 4
            || !is_int($header['mk'] ?? null) || !is_int($header['cnt'] ?? null)) {
            return null;
        }
        $end = (int)strpos($body, "\n");
        $nodes = json_decode(substr($body, 0, $end), true);
        if (!is_array($nodes) || !isset($nodes[$root])) {
            return null;
        }
        $entries = 0;
        $named = [];
        foreach ($nodes as $id => $node) {
            $level = $node[0] ?? null;
            $box = $node[1] ?? null;
            $items = $node[2] ?? null;
            if ($id >= $next || !is_int($level) || $level < 0 || ($box === null ? !empty($items) : !self::isBox($box))) {
                return null;
            }
            if ($level === 0) {
                if (!is_int($items) || $items < 0) {
                    return null;
                }
                $entries += $items;
                continue;
            }
            if (!is_array($items)) {
                return null;
            }
            foreach ($items as $item) {
                if (!is_int($item) || ($nodes[$item][0] ?? $level) >= $level || isset($named[$item])) {
                    return null;
                }
                $named[$item] = true;
            }
        }
        if ($entries * 40 !== strlen($body) - $end - 1) {
            return null;
        }
        $at = $end + 1;
        foreach ($nodes as $id => $node) {
            if ($node[0] === 0) {
                $nodes[$id][2] = $node[2] === 0 ? [] : array_chunk(unpack('P' . 5 * $node[2], $body, $at), 5);
                $at += 40 * $node[2];
            }
        }
        $tree = $this->newRTree($field, $size);
        $tree['nodes'] = $nodes;
        $tree['root'] = $root;
        $tree['next'] = $next;
        $tree['mk'] = $header['mk'];
        $tree['cnt'] = $header['cnt'];
        $tree['s'] = $header['s'];
        $tree['ck'] = $header['s'];
        $tree['e'] = $header['e'];
        $tree['bytes'] = strlen($body);
        return $tree;
    }


    private const STAMP = 2;





    public function readGlobalSpatialIndex(string $dbname, string $field): ?array
    {
        $path = $this->getGlobalSpatialIndexPath($dbname, $field);
        $this->cacheTouch[$path] = ++$this->cacheTick;
        if (array_key_exists($path, $this->globalSpatialIndexCache)) {
            $this->metrics['hits']++;
            $global = $this->globalSpatialIndexCache[$path];
        } else {
            $this->metrics['misses']++;
            $global = $this->globalSpatialHeader($path, $field);
            $this->globalSpatialIndexCache[$path] = $global;
            $this->cacheGrew = true;
        }
        if (isset($global['due']) && $this->multiLock === 0) {



            unset($global['due']);
            $global = $this->secondary->freshGlobalEntries($dbname, $global);
            $this->globalFieldIndex->deferGlobalWrite($dbname, 'grx', $field, $global);
        }
        return $global;
    }





    private function globalSpatialHeader(string $path, string $field): ?array
    {
        $header = $this->secondary->readSecondaryHeader($path);
        if (!is_array($header) || ($header['kind'] ?? null) !== 'grx' || ($header['v'] ?? null) !== 1 || ($header['field'] ?? null) !== $field || !is_array($header['sh'] ?? null)) {
            return null;
        }
        $global = ['le' => $header['le'] ?? null, 'sh' => []];
        foreach ($header['sh'] as $shardId => $entry) {
            if (\noneDB\Internal\Index\SecondaryFiles::isEntry($entry) && array_key_exists('b', $entry) && ($entry['b'] === null || self::isBox($entry['b']))) {
                $global['sh'][(int)$shardId] = $entry;
            }
        }
        if (($header['lv'] ?? null) !== self::STAMP) {



            $global['le'] = null;
            $global['due'] = true;
        }
        return $global;
    }






    public function globalSpatialFile(string $dbname, string $field): ?array
    {
        $global = $this->globalSpatialHeader($this->getGlobalSpatialIndexPath($dbname, $field), $field);
        unset($global['due']);
        return $global;
    }






    public function entryBoxHolds(?array $box, array $mbr): bool
    {
        $q = $this->quantizeBox($mbr);
        return $box !== null && $box[0] <= $q[0] && $box[1] <= $q[1] && $box[2] >= $q[2] && $box[3] >= $q[3];
    }

    public function writeGlobalSpatialIndex(string $dbname, string $field, array $global): void
    {
        $path = $this->getGlobalSpatialIndexPath($dbname, $field);
        $lock = $this->lockRegistry[$this->locks->getLockPath($dbname)] ?? null;
        $global['le'] = $lock === null ? null : $this->locks->registryEpoch($this->locks->getLockPath($dbname));
        $sh = [];
        foreach ($global['sh'] as $shardId => $entry) {
            $sh[(string)$shardId] = $entry;
        }
        $this->secondary->writeSecondaryFile($dbname, $path, ['kind' => 'grx', 'v' => 1, 'field' => $field, 'q' => self::RTREE_SCALE,
            'le' => $global['le'], 'lv' => self::STAMP, 'sh' => empty($sh) ? new \stdClass() : $sh], '');
        $this->globalSpatialIndexCache[$path] = $global;
        unset($this->lockRegistry[$this->locks->getLockPath($dbname)]['globals'][$path]);
    }




    public function updateGlobalSpatialShard(string $dbname, string $field, int $shardId, array $tree): void
    {
        $entry = $this->globalSpatialEntry($dbname, $shardId, $tree);
        if ($entry === null) {
            return;
        }
        $global = $this->secondary->freshGlobalEntries($dbname, $this->readGlobalSpatialIndex($dbname, $field) ?? ['le' => null, 'sh' => []]);
        $lockPath = $this->locks->getLockPath($dbname);
        if (($global['sh'][$shardId] ?? null) === $entry && $global['le'] === (isset($this->lockRegistry[$lockPath]) ? $this->locks->registryEpoch($lockPath) : null)) {
            return;
        }
        $global['sh'][$shardId] = $entry;
        $this->globalFieldIndex->deferGlobalWrite($dbname, 'grx', $field, $global);
    }





    private function globalSpatialEntry(string $dbname, int $shardId, array $tree): ?array
    {
        if ($tree['e'] === null) {
            return null;
        }
        $crc = $this->checkpoints->segmentCrc($this->segments->segDataPath($dbname, $shardId), (int)$tree['s']);
        return $crc === null ? null : ['s' => (int)$tree['s'], 'e' => $tree['e'], 'h' => $crc, 'b' => $tree['nodes'][$tree['root']][1]];
    }




    public function ensureSegmentSpatialIndex(string $dbname, string $field, ?int $shardId): array
    {
        $tree = $this->readSpatialIndex($dbname, $field, $shardId);
        if ($tree !== null) {
            return $tree;
        }
        if ($this->noWrites > 0) {
            throw new \RuntimeException("noneDB: no spatial index to read in a read-only check");
        }
        return $this->locks->withLock($dbname, true, function () use ($dbname, $field, $shardId) {
            $tree = $this->readSpatialIndex($dbname, $field, $shardId);
            if ($tree === null) {
                $nodeSize = $this->fieldIndex->getIndexManifest($dbname)['spatialOptions'][$field]['nodeSize'] ?? null;
                $tree = $this->buildSegmentSpatialIndex($dbname, $field, $shardId, $nodeSize ? ['nodeSize' => $nodeSize] : []);
                $this->writeSpatialIndex($dbname, $field, $tree, $shardId);
                if ($shardId !== null) {
                    $this->updateGlobalSpatialShard($dbname, $field, $shardId, $tree);
                }
            }
            return $tree;
        }, 'buildSpatialIndex');
    }





    public function rtreeSearchMBR(string $dbname, string $field, array $searchMBR, ?int $shardId = null): array
    {
        $tree = $this->ensureSegmentSpatialIndex($dbname, $field, $shardId);
        $boxes = is_array($searchMBR[0] ?? null) ? $searchMBR : [$searchMBR];
        return $this->rtreeSearch($tree, array_map([$this, 'quantizeBox'], $boxes));
    }




    public function rebuildSpatialIndexForDb($dbname, $field, $nodeSize = null)
    {
        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        $nodeSize = $nodeSize ?? $manifest['spatialOptions'][$field]['nodeSize'] ?? null;
        $options = $nodeSize ? ['nodeSize' => $nodeSize] : [];
        $segments = $this->segments->listSegments($dbname);
        if (!in_array(null, $segments, true)) {
            $segments[] = null;
        }
        foreach ($segments as $segment) {
            $path = $this->getSpatialIndexPath($dbname, $field, $segment);
            $this->io->fsUnlink($path);
            unset($this->spatialIndexCache[$path]);
        }
        $this->dropGlobalSpatialIndex($dbname, $field);
        $indexed = 0;
        $sharded = $this->segments->isSharded($dbname);
        $global = ['le' => null, 'sh' => []];
        foreach ($this->segments->listSegments($dbname) as $segment) {
            $tree = $this->buildSegmentSpatialIndex($dbname, $field, $segment, $options);
            $this->writeSpatialIndex($dbname, $field, $tree, $segment);
            $indexed += $tree['cnt'];
            if ($sharded && ($entry = $this->globalSpatialEntry($dbname, $segment, $tree)) !== null) {
                $global['sh'][$segment] = $entry;
            }
            unset($tree);
            $this->cache->evictBetweenSegments();
        }
        if ($sharded) {
            ksort($global['sh']);
            $this->writeGlobalSpatialIndex($dbname, $field, $global);
        }
        return $indexed;
    }




    public function removeSpatialShardFiles($dbname, $shardId)
    {
        foreach ($this->segments->listFilesWithPrefix($this->layout->genDir($dbname) . 'spatial/s' . (int)$shardId . '.', '/\.rx$/') as $file) {
            $this->io->fsUnlink($file);
            unset($this->spatialIndexCache[$file]);
        }
    }





    public function dropGlobalSpatialIndex(string $dbname, string $field): void
    {
        $path = $this->getGlobalSpatialIndexPath($dbname, $field);
        $this->io->fsUnlink($path);
        unset($this->globalSpatialIndexCache[$path]);
    }





    public function globalSpatialSkips(string $dbname, string $field, int $shardId, ?array $global, array $boxes): bool
    {
        $entry = $global['sh'][$shardId] ?? null;
        if ($entry === null || !$this->globalFieldIndex->globalEntryFits($dbname, $shardId, $entry, $global['le'])) {
            return false;
        }
        $quantized = array_map([$this, 'quantizeBox'], $boxes);
        foreach ($quantized as $box) {
            if (self::boxOverlaps($entry['b'], $box)) {
                return false;
            }
        }
        return !$this->globalFieldIndex->shardTailMayMatch($dbname, $shardId, $entry, function ($record) use ($field, $quantized) {
            $geometry = $record[$field] ?? null;
            if (!is_array($geometry) || !$this->geoJson->validateGeoJSON($geometry)['valid']) {
                return false;
            }
            $box = $this->quantizedMBR($geometry);
            foreach ($quantized as $q) {
                if (self::boxOverlaps($box, $q)) {
                    return true;
                }
            }
            return false;
        });
    }








    public function hasSpatialIndex(string $dbname, string $field, ?int $shardId = null): bool
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $shardId) {
            return $this->hasSpatialIndexUnlocked($dbname, $field, $shardId);
        });
    }

    private function hasSpatialIndexUnlocked(string $dbname, string $field, ?int $shardId = null): bool
    {
        if (!$this->segments->dbExists($dbname) || !in_array($field, $this->fieldIndex->getIndexManifest($dbname)['spatial'], true)) {
            return false;
        }
        return $shardId === null || in_array($shardId, $this->segments->listSegments($dbname), true);
    }















    public const RTREE_SCALE = 10000000;
}
}
namespace noneDB\Internal\Index\Spatial {

use function array_diff, array_key_exists, array_merge, array_values, in_array, is_int;




final class SpatialIndexApi
{

    private $k;

    private $rt;

    private $autoCreateDB;
    private $spatialIndexCache;
    private $spatialIndexEnabled;
    private $buffer;
    private $db;
    private $fieldIndex;
    private $io;
    private $layout;
    private $locks;
    private $rtree;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->db, $this->fieldIndex, $this->io, $this->layout, $this->locks, $this->rtree, $this->segments);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->spatialIndexCache = &$k->spatialIndexCache;
        $this->spatialIndexEnabled = &$k->spatialIndexEnabled;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->db = null;
        $this->fieldIndex = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->rtree = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }












    public function createSpatialIndex(string $dbname, string $field, array $options = []): array
    {
        \noneDB\Internal\Config\Configuration::checkNames($options, ['nodeSize'], 'option', ' of createSpatialIndex()');
        if (array_key_exists('nodeSize', $options) && (!is_int($options['nodeSize']) || $options['nodeSize'] < 4)) {
            throw new \InvalidArgumentException("noneDB: 'nodeSize' must be an integer of at least 4");
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname, $field, $options) {
            return $this->createSpatialIndexUnlocked($dbname, $field, $options);
        }, 'createSpatialIndex');
    }

    private function createSpatialIndexUnlocked(string $dbname, string $field, array $options = []): array
    {
        if (!$this->spatialIndexEnabled) {
            return ['success' => false, 'indexed' => 0, 'error' => 'Spatial indexing is disabled'];
        }
        if ($field === '' || $field === 'key') {
            return ['success' => false, 'indexed' => 0, 'error' => 'Invalid field name'];
        }
        $this->buffer->flushPendingBuffers($dbname);
        if (!$this->segments->dbExists($dbname)) {
            if (!$this->autoCreateDB) {
                return ['success' => false, 'indexed' => 0, 'error' => 'Database does not exist'];
            }
            $this->db->createDBUnlocked($dbname);
        }

        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        if (in_array($field, $manifest['spatial'], true)) {
            return ['success' => false, 'indexed' => 0, 'error' => "Spatial index already exists for field '$field'"];
        }

        $nodeSize = $options['nodeSize'] ?? null;
        $indexed = $this->rtree->rebuildSpatialIndexForDb($dbname, $field, $nodeSize);
        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        $manifest['spatial'][] = $field;
        if ($nodeSize !== null) {
            $manifest['spatialOptions'][$field] = ['nodeSize' => $nodeSize];
        }
        $this->fieldIndex->saveIndexManifest($dbname, $manifest);
        return ['success' => true, 'indexed' => $indexed, 'error' => null];
    }







    public function dropSpatialIndex(string $dbname, string $field): array
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname, $field) {
            return $this->dropSpatialIndexUnlocked($dbname, $field);
        }, 'dropSpatialIndex');
    }

    private function dropSpatialIndexUnlocked(string $dbname, string $field): array
    {
        foreach (array_merge([null], $this->segments->isSharded($dbname) ? $this->segments->listSegments($dbname) : []) as $segment) {
            foreach ([$this->rtree->getSpatialIndexPath($dbname, $field, $segment)] as $path) {
                $this->io->fsUnlink($path);
                unset($this->spatialIndexCache[$path]);
            }
        }
        $this->rtree->dropGlobalSpatialIndex($dbname, $field);

        if ($this->segments->dbExists($dbname)) {
            $manifest = $this->fieldIndex->getIndexManifest($dbname);
            $manifest['spatial'] = array_values(array_diff($manifest['spatial'], [$field]));
            unset($manifest['spatialOptions'][$field]);
            $this->fieldIndex->saveIndexManifest($dbname, $manifest);
        }
        return ['success' => true, 'error' => null];
    }






    public function getSpatialIndexes(string $dbname): array
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname) {
            return $this->getSpatialIndexesUnlocked($dbname);
        });
    }

    private function getSpatialIndexesUnlocked(string $dbname): array
    {
        return $this->segments->dbExists($dbname) ? $this->fieldIndex->getIndexManifest($dbname)['spatial'] : [];
    }







    public function rebuildSpatialIndex(string $dbname, string $field): array
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname, $field) {
            return $this->rebuildSpatialIndexUnlocked($dbname, $field);
        }, 'rebuildSpatialIndex');
    }

    private function rebuildSpatialIndexUnlocked(string $dbname, string $field): array
    {
        if (!$this->spatialIndexEnabled) {

            return ['success' => false, 'indexed' => 0, 'error' => 'Spatial indexing is disabled'];
        }
        $options = [];
        $nodeSize = $this->segments->dbExists($dbname) ? ($this->fieldIndex->getIndexManifest($dbname)['spatialOptions'][$field]['nodeSize'] ?? null) : null;
        if ($nodeSize) {
            $options['nodeSize'] = $nodeSize;
        }
        $this->dropSpatialIndexUnlocked($dbname, $field);
        return $this->createSpatialIndexUnlocked($dbname, $field, $options);
    }
}
}
namespace noneDB\Internal\Maintenance {

use function array_keys, array_values, asort, basename, bin2hex, count, fclose, fgets, fopen, is_array, json_decode, ksort,
microtime, random_bytes, strlen, substr, time;

use const SORT_NUMERIC;




final class Compaction
{

    private $k;

    private $rt;

    private $indexCache;
    private $autoCompactThreshold;
    private $verifiedIndexes;
    private $metrics;
    private $checkpoints;
    private $io;
    private $locks;
    private $recovery;
    private $recoveryLog;
    private $scope;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->checkpoints, $this->io, $this->locks, $this->recovery, $this->recoveryLog, $this->scope, $this->segments);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->indexCache = &$k->indexCache;
        $this->autoCompactThreshold = &$k->autoCompactThreshold;
        $this->verifiedIndexes = &$k->verifiedIndexes;
        $this->metrics = &$this->rt->metrics;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->checkpoints = null;
        $this->io = null;
        $this->locks = null;
        $this->recovery = null;
        $this->recoveryLog = null;
        $this->scope = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }








    public function deferCompaction($dbname, $shardId, array $index)
    {
        if (!$this->compactionDue($index)) {
            return;
        }
        $this->scope->runIndependent($dbname, 'compact:' . ($shardId === null ? 'main' : $shardId), function () use ($dbname, $shardId) {
            $index = $this->checkpoints->readJsonlIndex($dbname, $shardId);
            if ($index !== null && $this->compactionDue($index)) {
                $this->compactJsonl($dbname, $shardId);
            }
        });
    }


    private function compactionDue(array $index)
    {
        $garbage = (int)$index['d'];
        return $garbage > 0 && $garbage > (\noneDB\Internal\Storage\KeyIndex::count($index) + $garbage) * $this->autoCompactThreshold;
    }









    public function compactJsonl($dbname, $shardId = null)
    {
        return $this->locks->withLock($dbname, true, function () use ($dbname, $shardId) {
            $started = microtime(true);
            $this->scope->refuseUncommittedFile($this->segments->segDataPath($dbname, $shardId), 'compaction');
            $this->recovery->removeStaleTemp($this->segments->segDataPath($dbname, $shardId));
            $plan = null;
            for ($attempt = 0; $plan === null; $attempt++) {
                if ($attempt > 1) {
                    throw new \RuntimeException("noneDB: data file of database '{$dbname}' is corrupt and could not be repaired");
                }

                $index = $attempt === 0 ? $this->checkpoints->writableSegmentIndex($dbname, $shardId) : $this->checkpoints->repairSegmentIndex($dbname, $shardId, true);
                if ($index === null) {
                    return ['compacted' => 0, 'freed' => 0];
                }
                $plan = $this->planCompaction($dbname, $shardId, $index);
            }
            $path = $this->segments->segDataPath($dbname, $shardId);
            $live = $plan['live'];
            unset($plan['live']);
            ksort($live, SORT_NUMERIC);

            $newIndex = $this->checkpoints->newJsonlIndex();
            $newIndex['created'] = $index['created'] ?? time();
            $newIndex['n'] = $index['n'];
            $buffer = '';
            $offset = 0;
            $maxKey = -1;

            foreach ($live as $key => &$json) {
                $newIndex['p'][$key] = $offset;
                $newIndex['l'][$key] = strlen($json);
                $buffer .= $json . "\n";
                $offset += strlen($json) + 1;
                $maxKey = $key;
                $json = null;
            }
            unset($json);
            $newIndex['live'] = count($live);
            $live = null;



            $highest = ($shardId === null ? 0 : $shardId * $this->segments->shardSizeOf($dbname)) + (int)$index['n'] - 1;
            if ((int)$index['n'] > 0 && $maxKey < $highest) {
                $buffer .= '{"__nonedb_deleted":' . $highest . "}\n";
                $newIndex['t'] = 1;
            }

            $events = [];
            foreach ($plan['bad'] as $region) {
                $quarantine = $this->recovery->quarantineBytes($dbname, $shardId, $path, $region[0], $region[0] + $region[1]);
                $events[] = ['action' => 'drop-line', 'id' => $quarantine['id'], 'file' => basename($path),
                    'quarantine' => $quarantine['file'], 'bytesVerified' => true, 'powerLossDurable' => $quarantine['durable']];
            }


            $this->locks->bumpEpoch($dbname);
            $this->io->fsUnlink(\noneDB\Internal\Storage\Checkpoints::ckptPath($path));
            try {
                $replaced = $this->io->writeFileAtomic($path, $buffer, true);
            } catch (\RuntimeException $e) {
                throw new \RuntimeException("noneDB: compaction of database '{$dbname}' failed while writing data: " . $e->getMessage(), $e->getCode(), $e);
            }
            if (!$replaced) {
                throw new \RuntimeException("noneDB: compaction of database '{$dbname}' failed while writing data");
            }
            $newIndex['s'] = strlen($buffer);
            $newIndex['e'] = bin2hex(random_bytes(4));
            $this->indexCache[\noneDB\Internal\Storage\Checkpoints::ckptPath($path)] = $newIndex;
            $this->verifiedIndexes[\noneDB\Internal\Storage\Checkpoints::ckptPath($path)] = true;
            $this->checkpoints->writeCheckpoint($dbname, $shardId, $newIndex);
            foreach ($events as $event) {
                $this->recoveryLog->logRecoveryEvent($dbname, $event);
            }
            $this->metrics['compactions']++;
            $this->metrics['compactionSeconds'] += microtime(true) - $started;
            return ['compacted' => $newIndex['live'], 'freed' => (int)$index['d']];
        }, 'compact');
    }







    private function planCompaction($dbname, $shardId, array $index)
    {

        [$offsets, $lengths] = \noneDB\Internal\Storage\KeyIndex::locate($index, null);
        asort($offsets, SORT_NUMERIC);

        $starts = array_values($offsets);
        $keys = array_keys($offsets);
        unset($offsets);
        $count = count($keys);

        $size = $shardId === null ? null : $this->segments->shardSizeOf($dbname);
        $base = $shardId === null ? 0 : $shardId * $size;
        $limit = $shardId === null ? null : $base + $size;
        $fp = @fopen($this->segments->segDataPath($dbname, $shardId), 'rb');
        if ($fp === false) {
            return $count === 0 ? ['live' => [], 'bad' => []] : null;
        }
        $live = [];
        $bad = [];
        $next = 0;
        $pos = 0;
        try {
            while (($line = fgets($fp)) !== false) {
                $length = strlen($line);
                $end = $pos + $length;
                $owned = [];
                while ($next < $count && $starts[$next] < $end) {
                    $owned[] = $next++;
                }
                if (substr($line, -1) !== "\n") {
                    if (!empty($owned)) {
                        return null;
                    }
                    $bad[] = [$pos, $length];
                    break;
                }
                $json = substr($line, 0, -1);
                $whole = count($owned) === 1 && (int)$starts[$owned[0]] === $pos && (int)$lengths[$keys[$owned[0]]] === strlen($json);
                foreach ($owned as $i) {
                    $key = (int)$keys[$i];
                    $sub = $whole ? $json : substr($line, (int)$starts[$i] - $pos, (int)$lengths[$key]);
                    $record = json_decode($sub, true);
                    if (!is_array($record) || !isset($record['key']) || $record['key'] !== $key) {
                        return null;
                    }
                    $live[$key] = $sub;
                }
                if (!$whole) {
                    if (!empty($owned)) {
                        $bad[] = [$pos, $length];
                    } elseif ($this->checkpoints->classifyLine($json, $base, $limit) === null) {
                        $bad[] = [$pos, $length];
                    }
                }
                $pos = $end;
            }
        } finally {
            fclose($fp);
        }
        return $next < $count ? null : ['live' => $live, 'bad' => $bad];
    }
}
}
namespace noneDB\Internal\Maintenance {

use function array_column, array_filter, array_flip, array_is_list, array_key_exists, array_keys, array_map,
array_reverse, array_sum, array_unique, basename, bin2hex, chmod, clearstatcache, count, ctype_digit, dirname, fclose, fflush,
fgets, file_exists, file_get_contents, filesize, fopen, fread, fwrite, hash, hash_final, hash_init, hash_update,
hash_update_stream, in_array, intdiv, is_array, is_dir, is_file, is_int, is_link, is_string,
json_decode, json_encode, max, min, mkdir, preg_match, random_bytes, realpath, rmdir, rtrim, scandir, sort,
str_replace, strcmp, stream_get_contents, strlen, strncmp, substr, time, trim, unlink, usort;

use const DIRECTORY_SEPARATOR, LOCK_SH, SORT_STRING;




final class BackupRestore
{

    private $k;

    private $rt;


    private const SEGMENT = '(?:main|s(?:0|[1-9][0-9]*))';
    private const TOKEN = '(?:[a-z0-9_]{1,40}|[a-z0-9_]{0,24}-[0-9a-f]{12})';
    private const GENERATION_FILE = '#^(?:metadata|shards\.json|indexes\.json|rules|segments/' . self::SEGMENT . '\.(?:jsonl|kix)'
        . '|indexes/' . self::SEGMENT . '\.' . self::TOKEN . '\.fx|indexes/' . self::TOKEN . '\.gfx'
        . '|spatial/' . self::SEGMENT . '\.' . self::TOKEN . '\.rx|spatial/' . self::TOKEN . '\.grx'
        . '|buffer/pending\.jsonl|buffer/flushing\.(?:0|[1-9][0-9]*)\.jsonl)$#';
    private const RECOVERY_FILE = '#^recovery/(?!\.\.?$)[A-Za-z0-9._-]+$#';
    private const COMPLETE_LINES = '#^generations/[0-9]+/(?:segments|buffer)/[^/]+\.jsonl$#';
    private const CHUNK = 1048576;

    private $dbDir;
    private $noWrites;
    private $buffer;
    private $cache;
    private $checkpoints;
    private $integrity;
    private $io;
    private $layout;
    private $locks;
    private $recovery;
    private $recoveryLog;
    private $scope;
    private $shardInfo;
    private $store;
    private $sync;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->cache, $this->checkpoints, $this->integrity, $this->io, $this->layout, $this->locks, $this->recovery, $this->recoveryLog, $this->scope, $this->shardInfo, $this->store, $this->sync, $this->txnJournal);
    }





    public function bind(): void
    {
        $this->dbDir = &$this->k->dbDir;
        $this->noWrites = &$this->rt->noWrites;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->cache = null;
        $this->checkpoints = null;
        $this->integrity = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->recovery = null;
        $this->recoveryLog = null;
        $this->scope = null;
        $this->shardInfo = null;
        $this->store = null;
        $this->sync = null;
        $this->txnJournal = null;
        $this->k = null;
        $this->rt = null;
    }








    public function backup($dbname, $dir)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        $target = $this->backupTarget($dir);
        if (!$this->store->openStore(false)) {
            throw new \RuntimeException("noneDB: database '{$dbname}' does not exist");
        }


        return $this->store->withStoreLock(LOCK_SH, function () use ($dbname, $target) {
            $this->store->checkMaintenanceJournal();
            $store = $this->store->loadStoreRecord();
            if ($store === null || !in_array($this->store->keyCheck(), $store['keys'], true)) {
                throw new \RuntimeException("noneDB: the configured secretKey is not registered for the store in {$this->dbDir}", \noneDB::KEY_NOT_REGISTERED);
            }
            return $this->locks->withLock($dbname, false, function () use ($dbname, $target, $store) {
                $this->scope->refuseInUncommittedWrite($dbname, 'backup');
                if (!$this->layout->dbPresent($dbname)) {
                    throw new \RuntimeException("noneDB: database '{$dbname}' does not exist");
                }
                $this->noWrites++;
                try {
                    return $this->copyDatabase($dbname, $target, $store);
                } finally {
                    $this->noWrites--;
                }
            });
        });
    }





    private function backupTarget($dir)
    {
        if (!is_string($dir) || trim($dir) === '') {
            throw new \InvalidArgumentException('noneDB: backup() needs a directory');
        }
        $resolved = \noneDB\Internal\Config\Configuration::canonicalPath($dir);
        $root = rtrim($this->dbDir, '/\\');
        if ($resolved === $root || strncmp($resolved . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR, strlen($root) + 1) === 0) {
            throw new \InvalidArgumentException("noneDB: the backup directory {$dir} must lie outside dbDir");
        }
        if (file_exists($resolved) && (!is_dir($resolved) || count(scandir($resolved) ?: []) > 2)) {
            throw new \InvalidArgumentException("noneDB: the backup directory {$dir} must not exist or be an empty directory");
        }
        return $resolved;
    }




    private function copyDatabase($dbname, $target, array $store)
    {
        $takenAt = time();
        $home = $this->layout->dbHome($dbname);
        $generation = $this->layout->generationNumber($dbname);
        $genDir = $this->layout->genDir($dbname);
        $format = $this->layout->readFormatRecord($dbname);
        $info = $this->shardInfo->getShardInfoUnlocked($dbname);
        if (!is_array($info)) {
            throw new \RuntimeException("noneDB: the counters of database '{$dbname}' can't be read");
        }
        $sources = ['CURRENT' => $home . 'CURRENT', 'FORMAT' => $home . 'FORMAT'];
        foreach ($this->filesUnder($genDir) as $file) {
            if (preg_match(self::GENERATION_FILE, $file) === 1) {
                $sources['generations/' . $generation . '/' . $file] = $genDir . $file;
            }
        }
        foreach ($this->filesUnder($home . 'recovery/') as $file) {
            if (preg_match(self::RECOVERY_FILE, 'recovery/' . $file) === 1 && preg_match('/tmp[0-9a-f]{8}$/', $file) !== 1) {
                $sources['recovery/' . $file] = $home . 'recovery/' . $file;
            }
        }
        $buffered = 0;
        foreach ($sources as $path => $source) {
            if (preg_match('#^generations/[0-9]+/buffer/#', $path) === 1) {
                $buffered += count($this->buffer->readBufferRecords($source));
            }
        }
        $created = [];
        try {
            $this->makeBackupDirectory($target, $created);
            $files = [];
            foreach ($sources as $path => $source) {

                clearstatcache(true, $source);
                $length = preg_match(self::COMPLETE_LINES, $path) === 1 ? $this->checkpoints->lastNewlineIn($source, 0, (int)@filesize($source)) + 1
                    : (int)@filesize($source);
                $files[$path] = $this->writeBackupFile($target . '/' . $path, $this->chunks($source, $length, null, ''), $created);
            }
            $files['store.json'] = $this->writeBackupFile($target . '/store.json', [\noneDB\Internal\Storage\StoreRecord::sealRecord($store)], $created);
            $paths = array_keys($files);
            sort($paths, SORT_STRING);
            $entries = [];
            foreach ($paths as $path) {
                [$size, $sha256] = $files[$path];
                if (!$this->fileHolds($target . '/' . $path, $size, $sha256, '')) {
                    throw new \RuntimeException("noneDB: the backup copy of {$path} in {$target} does not read back as it was written");
                }
                $entries[] = ['path' => $path, 'size' => $size, 'sha256' => $sha256];
            }
            foreach (array_unique(array_map('dirname', array_map(function ($path) use ($target) {
                return $target . '/' . $path;
            }, $paths))) as $directory) {
                $this->sync->requireSync(null, $directory, 'dir');
            }
            $manifest = ['magic' => 'NONEDB4', 'kind' => 'backup', 'storageFormat' => \noneDB::STORAGE_FORMAT,
                'databaseId' => $format['databaseId'], 'name' => $dbname, 'generation' => $generation,
                'nextKey' => (int)$info['nextKey'], 'records' => (int)$info['totalRecords'], 'bufferedRecords' => $buffered,
                'takenAt' => $takenAt, 'files' => $entries];
            $tmp = $target . '/manifest.json.tmp' . bin2hex(random_bytes(4));
            $this->writeBackupFile($tmp, [\noneDB\Internal\Storage\StoreRecord::sealRecord($manifest)], $created);
            if (!$this->sync->renameWithRetry($tmp, $target . '/manifest.json')) {
                throw new \RuntimeException("noneDB: cannot write the manifest of the backup in {$target}");
            }
            $created[] = $target . '/manifest.json';
            $this->sync->requireSync(null, $target, 'dir');
        } catch (\Throwable $e) {
            $this->removeBackupFiles($created);
            throw $e;
        }
        return ['database' => $dbname, 'dir' => $target, 'databaseId' => $format['databaseId'], 'generation' => $generation,
            'nextKey' => $manifest['nextKey'], 'records' => $manifest['records'], 'bufferedRecords' => $buffered,
            'files' => count($entries), 'bytes' => array_sum(array_column($entries, 'size'))];
    }





    private function filesUnder($dir)
    {
        $files = [];
        $walk = function ($at, $prefix) use (&$walk, &$files) {
            foreach (@scandir($at) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (is_link($at . $entry)) {
                    throw new \RuntimeException("noneDB: {$at}{$entry} is a symbolic link; a database holds none");
                }
                if (is_dir($at . $entry)) {
                    $walk($at . $entry . '/', $prefix . $entry . '/');
                } elseif (is_file($at . $entry)) {
                    $files[] = $prefix . $entry;
                }
            }
        };
        $walk($dir, '');
        $walk = null;
        sort($files, SORT_STRING);
        return $files;
    }







    private function makeBackupDirectory($dir, array &$created)
    {
        $missing = [];
        for ($at = $dir; !is_dir($at); $at = dirname($at)) {
            $missing[] = $at;
        }
        foreach (array_reverse($missing) as $new) {
            if (!@mkdir($new, 0700) && !is_dir($new)) {
                throw new \RuntimeException("noneDB: cannot create the backup directory {$new}");
            }
            $created[] = $new;
            $this->sync->requireSync(null, dirname($new), 'dir');
        }
        @chmod($dir, 0700);
    }





    private function writeBackupFile($path, iterable $chunks, array &$created)
    {
        if (!is_dir(dirname($path))) {
            $this->makeBackupDirectory(dirname($path), $created);
        }
        $fp = @fopen($path, 'xb');
        if ($fp === false) {
            throw new \RuntimeException("noneDB: cannot create the backup file {$path}");
        }
        $created[] = $path;
        @chmod($path, 0600);
        try {
            $hash = hash_init('sha256');
            $size = 0;
            foreach ($chunks as $chunk) {
                if (fwrite($fp, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException("noneDB: cannot write the backup file {$path}");
                }
                hash_update($hash, $chunk);
                $size += strlen($chunk);
            }
            if (!fflush($fp)) {
                throw new \RuntimeException("noneDB: cannot write the backup file {$path}");
            }
            $this->sync->requireSync($fp, $path, 'file');
        } finally {
            fclose($fp);
        }
        return [$size, hash_final($hash)];
    }

    private function removeBackupFiles(array $created)
    {
        foreach (array_reverse($created) as $path) {
            if (is_dir($path) && !is_link($path)) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
    }









    public function restore($dir, $dbname, array $options)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        \noneDB\Internal\Config\Configuration::checkNames($options, ['force'], 'option', ' of restore()');
        $force = array_key_exists('force', $options) && \noneDB\Internal\Config\Configuration::optionBool('force', $options['force']);
        $backup = $this->readBackup($dir);
        try {
            return $this->restoreBackup($dbname, $backup, $force);
        } catch (\Throwable $e) {




            $this->layout->forgetDatabaseLayout($dbname);
            throw $e;
        }
    }




    private function restoreBackup($dbname, array $backup, $force)
    {


        $this->locks->withLock($dbname, false, function () use ($dbname, $backup, $force) {
            $this->restoreIdentity($dbname, $backup, $force);
        }, 'restore');
        return $this->locks->withLock($dbname, true, function () use ($dbname, $backup, $force) {
            $this->scope->refuseInUncommittedWrite($dbname, 'restore');
            [$state, $identity, $foreign] = $this->restoreIdentity($dbname, $backup, $force);


            $path = $this->locks->getLockPath($dbname);
            $late = $this->txnJournal->unsettled($path);
            if ($late) {
                $state = 'damaged';
            }
            if ($state === 'present') {
                $info = $this->shardInfo->getShardInfoUnlocked($dbname);
                $nextKey = is_array($info) ? (int)$info['nextKey'] : 0;
            } else {
                $nextKey = $state === 'absent' ? 0 : $this->damagedNextKey($dbname);
            }
            $prepare = function ($dir, $generation) use ($dbname, $backup, $identity, &$nextKey) {
                $nextKey = $this->prepareRestored($dbname, $dir, $generation, $backup, $identity, $nextKey);
            };
            if ($state === 'present') {
                $generation = $this->layout->switchGeneration($dbname, $prepare);
            } elseif ($state === 'absent') {
                $this->layout->createDatabaseFiles($dbname, $identity, $prepare);
                $generation = 1;
            } else {
                $generation = $this->layout->replaceDamagedGeneration($dbname, $identity, $prepare, $late);
            }



            $this->txnJournal->discard($dbname, $path);
            $this->cache->invalidateDbCaches($dbname);
            $manifest = $backup['manifest'];
            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => $foreign ? 'foreign-restore' : 'restore', 'generation' => $generation,
                'databaseId' => $manifest['databaseId'], 'takenAt' => $manifest['takenAt'], 'records' => $manifest['records']]);
            return ['database' => $dbname, 'generation' => $generation, 'nextKey' => $nextKey, 'records' => $manifest['records'],
                'bufferedRecords' => $manifest['bufferedRecords'], 'target' => $state, 'foreign' => $foreign];
        }, 'restore');
    }





    private function readBackup($dir)
    {
        $root = is_string($dir) && $dir !== '' ? realpath($dir) : false;
        $manifest = $root === false ? null : \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($root . '/manifest.json'), 'backup');
        if ($manifest === null || !$this->validManifest($manifest)) {
            throw $this->refused($dir, 'it has no valid manifest.json (an interrupted backup has none)');
        }
        $generation = $manifest['generation'];
        $previous = null;
        foreach ($manifest['files'] as $entry) {
            $path = $entry['path'];
            if (!$this->backupFile($path, $generation) || ($previous !== null && strcmp($previous, $path) >= 0)) {
                throw $this->refused($dir, "its manifest lists {$path}, which is not a file of a backup in its place");
            }
            $previous = $path;
            $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (realpath($file) !== $file || !$this->fileHolds($file, $entry['size'], $entry['sha256'], '')) {
                throw $this->refused($dir, "{$path} does not match its manifest");
            }
        }
        $listed = array_flip(array_column($manifest['files'], 'path'));
        foreach (['FORMAT', 'CURRENT', 'store.json', "generations/{$generation}/metadata"] as $required) {
            if (!isset($listed[$required])) {
                throw $this->refused($dir, "it has no {$required}");
            }
        }
        $format = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($root . '/FORMAT'), 'database');
        $current = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($root . '/CURRENT'), 'current');
        $metadata = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents("{$root}/generations/{$generation}/metadata"), 'generation');
        if ($format === null || !$this->layout->validIdentity($format, $manifest['name']) || $format['databaseId'] !== $manifest['databaseId']
            || $current === null || ($current['databaseId'] ?? null) !== $format['databaseId'] || ($current['generation'] ?? null) !== $generation
            || $metadata === null || ($metadata['generation'] ?? null) !== $generation || !$this->layout->validIdentity($metadata, $manifest['name'])
            || json_encode($this->layout->identityOf($metadata)) !== json_encode($this->layout->identityOf($format))
            || !in_array($metadata['layout'] ?? null, ['single', 'sharded'], true)) {
            throw $this->refused($dir, 'its FORMAT, CURRENT and metadata do not agree with its manifest');
        }
        return ['dir' => $root, 'manifest' => $manifest, 'format' => $format, 'metadata' => $metadata];
    }

    private function validManifest(array $manifest)
    {
        foreach (['generation' => 1, 'nextKey' => 0, 'records' => 0, 'bufferedRecords' => 0, 'takenAt' => 0] as $member => $least) {
            if (!is_int($manifest[$member] ?? null) || $manifest[$member] < $least) {
                return false;
            }
        }
        if (($manifest['storageFormat'] ?? null) !== \noneDB::STORAGE_FORMAT || !is_string($manifest['databaseId'] ?? null)
            || !is_string($manifest['name'] ?? null) || !is_array($manifest['files'] ?? null) || !array_is_list($manifest['files'])) {
            return false;
        }
        foreach ($manifest['files'] as $entry) {
            if (!is_array($entry) || array_keys($entry) !== ['path', 'size', 'sha256'] || !is_string($entry['path'])
                || !is_int($entry['size']) || $entry['size'] < 0 || !is_string($entry['sha256']) || preg_match('/^[0-9a-f]{64}$/', $entry['sha256']) !== 1) {
                return false;
            }
        }
        return true;
    }




    private function backupFile($path, $generation)
    {
        $prefix = 'generations/' . $generation . '/';
        return in_array($path, ['FORMAT', 'CURRENT', 'store.json'], true) || preg_match(self::RECOVERY_FILE, $path) === 1
            || (strncmp($path, $prefix, strlen($prefix)) === 0 && preg_match(self::GENERATION_FILE, substr($path, strlen($prefix))) === 1);
    }

    private function refused($dir, $why)
    {
        return new \RuntimeException('noneDB: the backup in ' . (is_string($dir) ? $dir : '(no directory)') . " can't be restored: {$why}", \noneDB::RESTORE_REFUSED);
    }






    private function restoreIdentity($dbname, array $backup, $force)
    {
        $state = $this->layout->restoreTargetState($dbname);
        $theirs = $backup['format'];
        $format = $state === 'absent' ? null : $this->layout->readFormatRecord($dbname);
        if ($format !== null) {
            $foreign = $format['databaseId'] !== $theirs['databaseId'];
            $identity = $this->layout->identityOf($format);
        } else {
            $foreign = $theirs['name'] !== $dbname;
            $identity = $this->layout->identityOf($theirs);
            if ($foreign) {
                $identity['databaseId'] = \noneDB\Internal\Storage\StoreRecord::uuid4();
                $identity['name'] = $dbname;
                $identity['createdAt'] = time();
            }
        }
        if ($foreign && !$force) {
            throw new \RuntimeException("noneDB: the backup in {$backup['dir']} is of another database ('{$theirs['name']}'); "
                . "restore it with ['force' => true] to load it as database '{$dbname}'", \noneDB::RESTORE_REFUSED);
        }
        if ($backup['metadata']['layout'] === 'sharded' && $identity['shardSize'] !== $theirs['shardSize']) {
            throw new \RuntimeException("noneDB: the backup in {$backup['dir']} has shards of {$theirs['shardSize']} records, database "
                . "'{$dbname}' of {$identity['shardSize']}; restore it into a database of its own", \noneDB::RESTORE_REFUSED);
        }
        return [$state, $identity, $foreign];
    }





    private function damagedNextKey($dbname)
    {
        $next = 0;
        $root = $this->layout->dbHome($dbname) . 'generations/';
        foreach (@scandir($root) ?: [] as $generation) {
            if (!ctype_digit((string)$generation)) {
                continue;
            }
            foreach (@scandir($root . $generation . '/segments') ?: [] as $file) {
                if (preg_match('/^' . self::SEGMENT . '\.jsonl$/', $file) !== 1) {
                    continue;
                }
                $fp = @fopen($root . $generation . '/segments/' . $file, 'rb');
                while ($fp !== false && ($line = fgets($fp)) !== false) {
                    if (substr($line, -1) === "\n" && ($entry = $this->checkpoints->classifyLine(substr($line, 0, -1), 0, null)) !== null) {
                        $next = max($next, $entry[1] + 1);
                    }
                }
                if ($fp !== false) {
                    fclose($fp);
                }
            }
        }
        return $next;
    }







    private function prepareRestored($dbname, $dir, $generation, array $backup, array $identity, $nextKey)
    {
        $manifest = $backup['manifest'];
        $layout = $backup['metadata']['layout'];
        $prefix = 'generations/' . $manifest['generation'] . '/';
        $top = max($nextKey, $manifest['nextKey']);

        $tombstone = '';
        $tombstoned = null;
        if ($nextKey > $manifest['nextKey']) {
            $tombstone = '{"__nonedb_deleted":' . ($nextKey - 1) . "}\n";
            $tombstoned = 'segments/' . ($layout === 'single' ? 'main' : 's' . intdiv($nextKey - 1, $identity['shardSize'])) . '.jsonl';
        }
        $copied = [];
        foreach ($manifest['files'] as $entry) {
            if (strncmp($entry['path'], $prefix, strlen($prefix)) !== 0 || $entry['path'] === $prefix . 'metadata') {
                continue;
            }
            $file = substr($entry['path'], strlen($prefix));
            $this->copyIntoGeneration($backup['dir'] . '/' . $entry['path'], $entry['size'], $entry['sha256'], $dir . $file, $file === $tombstoned ? $tombstone : '');
            $copied[$file] = true;
        }
        if ($tombstoned !== null && !isset($copied[$tombstoned])) {
            $this->copyIntoGeneration(null, 0, hash('sha256', ''), $dir . $tombstoned, $tombstone);
        }
        $this->layout->writeGenerationMetadata($dbname, $generation, $identity, $layout);
        if ($layout === 'sharded' && $tombstoned !== null) {
            $meta = json_decode((string)@file_get_contents($dir . 'shards.json'), true);
            if (!is_array($meta) || !is_array($meta['shards'] ?? null)) {
                throw new \RuntimeException("noneDB: the shard list of the backup in {$backup['dir']} is unreadable", \noneDB::RESTORE_REFUSED);
            }
            $shard = intdiv($nextKey - 1, $identity['shardSize']);
            if (!in_array($shard, array_map('intval', array_column($meta['shards'], 'id')), true)) {
                $meta['shards'][] = \noneDB\Internal\Sharding\ShardMeta::newShardEntry($shard);
                usort($meta['shards'], function ($a, $b) {
                    return (int)$a['id'] <=> (int)$b['id'];
                });
            }
            $meta['nextKey'] = $nextKey;
            $json = $this->io->encodeJson($meta);
            if ($json === false || !$this->io->writeFileAtomic($dir . 'shards.json', $json . "\n", 'durable')) {
                throw new \RuntimeException("noneDB: cannot write the shard list of the restored generation of database '{$dbname}'");
            }
        }
        [$report, $info] = $this->layout->withGenerationView($dbname, $generation, $identity, function () use ($dbname) {
            return [$this->integrity->integrityReport($dbname), $this->shardInfo->getShardInfoUnlocked($dbname)];
        });
        if ($report['rules']['file'] === 'invalid' || $report['rules']['file'] === 'unsupported') {
            throw new \RuntimeException("noneDB: the rules in the backup in {$backup['dir']} are " . ($report['rules']['file'] === 'invalid' ? 'damaged' : 'of a version this library doesn\'t know')
                . '; nothing was restored', \noneDB::RESTORE_REFUSED);
        }
        $meta = array_filter($report['indexMismatches'], function ($mismatch) {
            return $mismatch['index'] === 'meta';
        });
        $restoredKey = is_array($info) ? (int)$info['nextKey'] : -1;
        if ($report['records'] !== $manifest['records'] || $report['bufferedRecords'] !== $manifest['bufferedRecords'] || !empty($meta) || $restoredKey !== $top) {
            throw new \RuntimeException("noneDB: the restored generation of database '{$dbname}' does not verify: {$report['records']} records of "
                . "{$manifest['records']}, {$report['bufferedRecords']} buffered of {$manifest['bufferedRecords']}, next key {$restoredKey} of {$top}"
                . (empty($meta) ? '' : ', the shard list does not fit the data') . '; nothing was restored', \noneDB::RESTORE_REFUSED);
        }
        return $top;
    }





    private function copyIntoGeneration($source, $size, $sha256, $target, $suffix)
    {
        $file = basename(dirname($target)) . '/' . basename($target);

        $mode = preg_match('#(?:^|/)(?:segments|buffer)/[^/]+\.jsonl$#', $file) === 1 || basename($target) === 'rules' ? 'replace'
            : (in_array(basename($target), ['shards.json', 'indexes.json'], true) ? 'durable' : 'derived');
        if (!$this->io->writeFileAtomic($target, $this->chunks($source, $size, $sha256, $suffix), $mode)) {
            throw new \RuntimeException("noneDB: cannot write {$file} of the restored generation");
        }
        if (!$this->fileHolds($target, $size, $sha256, $suffix)) {
            throw new \RuntimeException("noneDB: {$file} of the restored generation does not read back as it was copied");
        }
    }






    private function chunks($path, $length, $sha256, $suffix)
    {
        if ($path !== null) {
            $fp = @fopen($path, 'rb');
            if ($fp === false) {
                throw new \RuntimeException("noneDB: cannot read {$path}");
            }
            try {
                $hash = hash_init('sha256');
                for ($left = $length; $left > 0; $left -= strlen($chunk)) {
                    $chunk = (string)fread($fp, min(self::CHUNK, $left));
                    if ($chunk === '') {
                        throw new \RuntimeException("noneDB: {$path} changed while it was copied");
                    }
                    hash_update($hash, $chunk);
                    yield $chunk;
                }
                if ($sha256 !== null && hash_final($hash) !== $sha256) {
                    throw new \RuntimeException("noneDB: {$path} changed while it was copied", \noneDB::RESTORE_REFUSED);
                }
            } finally {
                fclose($fp);
            }
        }
        if ($suffix !== '') {
            yield $suffix;
        }
    }




    private function fileHolds($path, $size, $sha256, $suffix)
    {
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path) || filesize($path) !== $size + strlen($suffix)) {
            return false;
        }
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return false;
        }
        $hash = hash_init('sha256');
        $read = $size > 0 ? hash_update_stream($hash, $fp, $size) : 0;
        $rest = (string)stream_get_contents($fp);
        fclose($fp);
        return $read === $size && hash_final($hash) === $sha256 && $rest === $suffix;
    }
}
}
namespace noneDB\Internal\Maintenance {

use function array_column, array_diff, array_filter, array_key_exists, array_keys, array_map, array_merge,
array_reverse, array_shift, array_unique, array_values, bin2hex, clearstatcache, count, dirname, explode, fclose,
fflush, file_exists, file_get_contents, flock, fopen, fread, fseek, fwrite, implode, in_array, is_array, is_dir,
is_file, is_int, is_link, is_string, json_decode, json_encode, preg_match, random_bytes, rtrim, scandir, sort,
str_pad, trim, unlink;

use const JSON_PRESERVE_ZERO_FRACTION, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, LOCK_EX, LOCK_NB,
LOCK_UN, SORT_STRING;




final class KeyMaintenance
{

    private $k;

    private $rt;

    private $dbDir;
    private $maintenanceDepth;
    private $storeState;
    private $io;
    private $locks;
    private $recovery;
    private $store;
    private $sync;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->io, $this->locks, $this->recovery, $this->store, $this->sync, $this->txnJournal);
    }





    public function bind(): void
    {
        $rt = $this->rt;
        $this->dbDir = &$this->k->dbDir;
        $this->maintenanceDepth = &$rt->maintenanceDepth;
        $this->storeState = &$rt->storeState;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->io = null;
        $this->locks = null;
        $this->recovery = null;
        $this->store = null;
        $this->sync = null;
        $this->txnJournal = null;
        $this->k = null;
        $this->rt = null;
    }


















    public static function migrateKey(string $dbDir, string $oldKey, string $newKey, array $options = []): array
    {
        self::checkOptions($options, ['abort', 'durability'], 'migrateKey()');
        $result = ['success' => false, 'databases' => [], 'storeManifest' => null, 'error' => null, 'code' => null];
        if (trim($oldKey) === '' || trim($newKey) === '') {
            $result['error'] = 'Both keys must be non-empty strings';
            return $result;
        }
        if (in_array($newKey, \noneDB\Internal\Cache\Runtime::get()->placeholderKeys, true)) {
            $result['error'] = 'The new key is a placeholder; generate a random one';
            return $result;
        }
        if ($oldKey === $newKey) {
            $result['error'] = 'The new key is the same as the old key';
            return $result;
        }
        return self::maintenanceCall($dbDir, $oldKey, $result, $options, function (self $db) use ($oldKey, $newKey, $options) {
            return $db->rotateKey($oldKey, $newKey, $options['abort'] ?? false);
        });
    }





    public static function registerKey(string $dbDir, string $registeredKey, string $newKey, array $options = []): array
    {
        self::checkOptions($options, ['durability'], 'registerKey()');
        $result = ['success' => false, 'storeManifest' => null, 'error' => null, 'code' => null];
        if (trim($newKey) === '' || in_array($newKey, \noneDB\Internal\Cache\Runtime::get()->placeholderKeys, true)) {
            $result['error'] = 'The new key must be a non-empty string and not a placeholder';
            return $result;
        }
        return self::maintenanceCall($dbDir, $registeredKey, $result, $options, function (self $db) use ($newKey) {
            return $db->addStoreKey(\noneDB\Internal\Storage\StoreRecord::keyCheckOf($newKey));
        });
    }










    public static function repairStore(string $dbDir, array $keys, array $options = []): array
    {
        self::checkOptions($options, ['manifest', 'confirmManualRebuild', 'durability'], 'repairStore()');
        $result = ['success' => false, 'mode' => null, 'complete' => false, 'storeManifest' => null, 'error' => null, 'code' => null];
        $keys = array_values(array_filter($keys, 'is_string'));
        if (empty($keys)) {
            $result['error'] = 'At least one key is needed';
            return $result;
        }
        return self::maintenanceCall($dbDir, $keys[0], $result, $options, function (self $db) use ($keys, $options) {
            return $db->rebuildStoreRecord($keys, $options);
        });
    }






    private static function checkOptions(array $options, array $known, string $method): void
    {
        \noneDB\Internal\Config\Configuration::checkNames($options, $known, 'option', " of {$method}");
        foreach (['abort', 'confirmManualRebuild'] as $name) {
            if (array_key_exists($name, $options)) {
                \noneDB\Internal\Config\Configuration::optionBool($name, $options[$name]);
            }
        }
        if (array_key_exists('manifest', $options) && !is_string($options['manifest']) && !is_array($options['manifest'])) {
            throw new \InvalidArgumentException("noneDB: 'manifest' must be a file path or a store record (array)");
        }
        if (array_key_exists('durability', $options)) {
            \noneDB\Internal\Config\Configuration::durabilityValue($options['durability']);
        }
    }






    private static function maintenanceCall(string $dbDir, string $key, array $result, array $options, callable $fn): array
    {
        if (!empty(\noneDB\Internal\Cache\Runtime::get()->lockRegistry)) {
            $result['error'] = 'Maintenance can\'t run while this process holds a database lock (inside a database operation)';
            return $result;
        }
        $dbDir = rtrim($dbDir, '/\\') . '/';
        if (!is_dir($dbDir)) {
            $result['error'] = "Directory not found: {$dbDir}";
            return $result;
        }
        try {
            \noneDB\Internal\Cache\CacheManager::clearStaticCache();

            $instance = new \noneDB(['secretKey' => $key, 'dbDir' => $dbDir, 'autoCreateDB' => false,
                'durability' => $options['durability'] ?? 'performance']);
            $out = $fn(\noneDB\Internal\Core\Kernel::of($instance)->keyMaintenance);
            unset($instance);
            \noneDB\Internal\Cache\CacheManager::clearStaticCache();
            if (is_array($out['storeManifest'] ?? null)) {

                $out['storeManifest'] = json_decode(\noneDB\Internal\Storage\StoreRecord::sealRecord($out['storeManifest']), true);
            }
            return array_merge($result, $out, ['success' => true]);
        } catch (\RuntimeException $e) {
            \noneDB\Internal\Cache\CacheManager::clearStaticCache();
            return array_merge($result, ['error' => $e->getMessage(), 'code' => $e->getCode()]);
        }
    }



    private function journalPath()
    {
        return $this->dbDir . '.nonedb-maintenance/journal.json';
    }

    private function readJournal()
    {
        $path = $this->journalPath();
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $journal = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($path), 'journal');
        if ($journal === null) {
            throw new \RuntimeException("noneDB: the maintenance journal in {$this->dbDir} is unreadable; nothing is changed", \noneDB::FORMAT_DAMAGED);
        }
        return $journal;
    }

    private function writeJournal(array $journal)
    {
        $dir = $this->dbDir . '.nonedb-maintenance';
        if (!is_dir($dir) && !$this->io->makeDirectory($dir)) {
            throw new \RuntimeException("noneDB: cannot create {$dir}");
        }
        if (!$this->store->writeStoreFile($this->journalPath(), \noneDB\Internal\Storage\StoreRecord::sealRecord(['magic' => 'NONEDB4', 'kind' => 'journal'] + $journal))) {
            throw new \RuntimeException("noneDB: cannot write the maintenance journal in {$this->dbDir}");
        }
    }






    private function closeJournal()
    {
        @unlink($this->journalPath());
        $this->recovery->removeStaleTemp($this->journalPath());
        $this->sync->requireSync(null, $this->dbDir . '.nonedb-maintenance', 'dir', true);
    }












    private function lockMaintenanceTargets(array $names)
    {
        $locators = array_keys($names);
        sort($locators, SORT_STRING);
        $handles = [];
        foreach ($locators as $locator) {
            $path = $this->dbDir . $locator . '.ndb4/LOCK';
            $fp = is_dir(dirname($path)) ? @fopen($path, 'c+be') : false;
            $locked = $fp !== false && flock($fp, LOCK_EX | LOCK_NB);



            $open = $locked && fseek($fp, \noneDB\Internal\Recovery\TxnJournal::HEADER) === 0
                && \noneDB\Internal\Recovery\TxnJournal::parseHeader((string)fread($fp, \noneDB\Internal\Recovery\TxnJournal::LINES - \noneDB\Internal\Recovery\TxnJournal::HEADER)) !== null;
            if (!$locked || $open) {
                if ($fp !== false) {
                    fclose($fp);
                }
                foreach ($handles as $held) {
                    flock($held, LOCK_UN);
                    fclose($held);
                }
                throw new \RuntimeException("noneDB: database '{$names[$locator]}' ({$locator}.ndb4) "
                    . ($open ? 'has a transaction that could not be undone or completed (checkIntegrity() says more); nothing was changed'
                        : 'is in use; stop the application processes and run the maintenance again'), \noneDB::MAINTENANCE_BUSY);
            }
            $handles[$locator] = $fp;
        }
        return $handles;
    }

    private static function releaseMaintenanceTargets(array $handles)
    {
        foreach ($handles as $fp) {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }




    private function markMaintenance($fp, $on, $path)
    {
        fseek($fp, 0);
        $raw = trim((string)fread($fp, \noneDB\Internal\Concurrency\LockManager::LOCK_STATE_SIZE), " \0");
        $tokens = $raw === '' ? [] : explode(' ', $raw);
        $state = (string)array_shift($tokens);
        $gen = preg_match('/^([0-9]{1,18}):[0-9a-f]{8}$/', $state, $m) === 1 ? (int)$m[1] : 0;
        $tokens = array_values(array_filter($tokens, function ($t) {
            return $t !== '' && $t !== 'm';
        }));
        if ($on) {
            $tokens[] = 'm';
        }
        $record = str_pad(trim(($gen + 1) . ':' . bin2hex(random_bytes(4)) . ' ' . implode(' ', $tokens)), \noneDB\Internal\Concurrency\LockManager::LOCK_STATE_SIZE);
        fseek($fp, 0);
        if (fwrite($fp, $record) !== \noneDB\Internal\Concurrency\LockManager::LOCK_STATE_SIZE || !fflush($fp)) {
            throw new \RuntimeException("noneDB: cannot write a database state record in {$this->dbDir}");
        }

        $this->sync->requireSync($fp, $path, 'file');
    }




    private function clearMaintenanceMarks(array $locators)
    {
        foreach ($locators as $locator) {
            $path = $this->dbDir . $locator . '.ndb4/LOCK';
            if (!is_file($path)) {
                continue;
            }
            $fp = @fopen($path, 'c+be');
            if ($fp === false) {
                throw new \RuntimeException("noneDB: cannot open the lock of database {$locator}");
            }
            try {
                $this->locks->acquireFlock($fp, LOCK_EX, $locator);
                $this->markMaintenance($fp, false, $path);
                flock($fp, LOCK_UN);
            } finally {
                fclose($fp);
            }
        }
    }




    private function applyCommittedJournal(array $journal)
    {
        try {
            $this->store->writeStoreCopies($journal['store']);
            $this->clearMaintenanceMarks($journal['clear'] ?? []);
            $this->closeJournal();
        } catch (\RuntimeException $e) {
            if ($e->getCode() === \noneDB::OUTCOME_UNKNOWN) {
                throw $e;
            }


            throw new \RuntimeException("noneDB: the maintenance of the store in {$this->dbDir} is committed but not completed ("
                . $e->getMessage() . "); run it again", \noneDB::MAINTENANCE_IN_PROGRESS, $e);
        }
        unset($this->storeState[$this->dbDir]);
        $this->txnJournal->removeUnnamedMarkers();
        return $journal['store'];
    }










    private function settleTransactions(): void
    {
        $depth = $this->maintenanceDepth;
        $this->maintenanceDepth = 0;
        try {
            foreach (@scandir($this->dbDir) ?: [] as $entry) {
                $fp = preg_match('/^[0-9a-f]{32}\.ndb4$/', $entry) === 1 && !is_link($this->dbDir . $entry) ? \noneDB\Internal\Recovery\TxnJournal::openLockFile($this->dbDir . $entry . '/LOCK') : false;
                if ($fp === false) {
                    continue;
                }

                $open = is_array($this->txnJournal->headerThrough($fp)) && flock($fp, LOCK_EX | LOCK_NB);
                fclose($fp);
                $format = $open ? \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($this->dbDir . $entry . '/FORMAT'), 'database') : null;
                if (!is_array($format) || !is_string($format['name'] ?? null)) {
                    continue;
                }
                $lock = $this->locks->getLockPath($format['name']);
                if ($lock !== $this->dbDir . $entry . '/LOCK') {
                    continue;
                }
                try {
                    $this->locks->withLock($format['name'], true, function () use ($format, $lock) {
                        $this->txnJournal->closeAbandoned($format['name'], $lock);
                    }, 'recovery');
                } catch (\RuntimeException $e) {

                }
            }
        } finally {
            $this->maintenanceDepth = $depth;
        }
    }

    private function rotateKey($oldKey, $newKey, $abort)
    {
        $this->maintenanceDepth++;
        try {
            return $this->store->withStoreLock(LOCK_EX, function () use ($oldKey, $newKey, $abort) {
                $journal = $this->readJournal();
                if ($journal !== null) {
                    return $this->resumeRotation($journal, $abort);
                }
                $this->settleTransactions();
                $store = $this->store->loadStoreRecord();
                $oldCheck = \noneDB\Internal\Storage\StoreRecord::keyCheckOf($oldKey);
                if ($store === null || !in_array($oldCheck, $store['keys'], true)) {
                    throw new \RuntimeException("noneDB: the old key is not registered for the store in {$this->dbDir}", \noneDB::KEY_NOT_REGISTERED);
                }

                $targets = [];
                foreach (@scandir($this->dbDir) ?: [] as $entry) {
                    if (preg_match('/^([0-9a-f]{32})\.ndb4$/', $entry, $m) !== 1 || is_link($this->dbDir . $entry)) {
                        continue;
                    }
                    $format = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($this->dbDir . $entry . '/FORMAT'), 'database');
                    if (!is_array($format) || !is_string($format['name'] ?? null) || \noneDB\Internal\Storage\StoreRecord::locatorOf($format['name'], $oldKey) !== $m[1]) {
                        continue;
                    }
                    $to = \noneDB\Internal\Storage\StoreRecord::locatorOf($format['name'], $newKey);
                    if (file_exists($this->dbDir . $to . '.ndb4')) {
                        throw new \RuntimeException("noneDB: the new key's directory for database '{$format['name']}' already exists", \noneDB::MAINTENANCE_BUSY);
                    }
                    $targets[] = ['name' => $format['name'], 'from' => $m[1], 'to' => $to, 'databaseId' => $format['databaseId'], 'done' => false];
                }
                $handles = $this->lockMaintenanceTargets(array_column($targets, 'name', 'from'));
                $target = $store;
                $target['keys'] = array_values(array_unique(array_merge(array_diff($store['keys'], [$oldCheck]), [\noneDB\Internal\Storage\StoreRecord::keyCheckOf($newKey)])));
                sort($target['keys'], SORT_STRING);
                $target['seq'] = $store['seq'] + 1;
                $journal = ['op' => 'rotate', 'id' => bin2hex(random_bytes(8)), 'state' => 'STARTED', 'targets' => $targets,
                    'store' => $target, 'clear' => array_column($targets, 'to')];
                try {
                    $this->writeJournal($journal);
                    foreach ($targets as $t) {
                        $this->markMaintenance($handles[$t['from']], true, $this->dbDir . $t['from'] . '.ndb4/LOCK');
                    }
                } finally {
                    self::releaseMaintenanceTargets($handles);
                }
                return $this->resumeRotation($journal, $abort);
            }, true);
        } finally {
            $this->maintenanceDepth--;
        }
    }




    private function resumeRotation(array $journal, $abort)
    {
        if ($journal['op'] !== 'rotate') {
            throw new \RuntimeException("noneDB: another maintenance ({$journal['op']}) of the store in {$this->dbDir} is unfinished; run it again", \noneDB::MAINTENANCE_IN_PROGRESS);
        }
        if ($journal['state'] === 'COMMITTED') {
            $store = $this->applyCommittedJournal($journal);
            return ['databases' => array_column($journal['targets'], 'name'), 'storeManifest' => $store];
        }
        if ($abort) {
            $this->undoRotationRenames($journal);
            return ['databases' => [], 'storeManifest' => $this->store->loadStoreRecord(), 'aborted' => true];
        }
        foreach ($journal['targets'] as $i => $t) {
            $from = $this->dbDir . $t['from'] . '.ndb4';
            $to = $this->dbDir . $t['to'] . '.ndb4';
            if (is_dir($from) && !file_exists($to)) {

                $this->locks->closeKeptHandle($from . '/LOCK');
                if (!$this->sync->renameWithRetry($from, $to)) {
                    throw new \RuntimeException("noneDB: could not rename the directory of database '{$t['name']}'; run migrateKey() again");
                }
            }
            $journal['targets'][$i]['done'] = true;

            $format = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($to . '/FORMAT'), 'database');
            $current = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($to . '/CURRENT'), 'current');
            $metadata = $current === null || !is_int($current['generation'] ?? null) ? null
                : \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($to . '/generations/' . $current['generation'] . '/metadata'), 'generation');
            if ($format === null || ($format['databaseId'] ?? null) !== $t['databaseId'] || ($current['databaseId'] ?? null) !== $t['databaseId']
                || ($metadata['databaseId'] ?? null) !== $t['databaseId']) {
                $this->undoRotationRenames($journal);
                throw new \RuntimeException("noneDB: database '{$t['name']}' failed verification during the key rotation; nothing was changed", \noneDB::FORMAT_DAMAGED);
            }
        }

        $this->sync->requireSync(null, $this->dbDir, 'dir');
        $journal['state'] = 'COMMITTED';
        $this->writeJournal($journal);
        $store = $this->applyCommittedJournal($journal);
        return ['databases' => array_column($journal['targets'], 'name'), 'storeManifest' => $store];
    }






    private function undoRotationRenames(array $journal)
    {
        foreach (array_reverse($journal['targets']) as $t) {
            $from = $this->dbDir . $t['from'] . '.ndb4';
            $to = $this->dbDir . $t['to'] . '.ndb4';
            clearstatcache(true, $from);
            clearstatcache(true, $to);
            if (is_dir($to) && !file_exists($from) && !$this->sync->renameWithRetry($to, $from)) {
                throw new \RuntimeException("noneDB: could not move database '{$t['name']}' back; the key rotation stays open: run migrateKey() with ['abort' => true] again", \noneDB::MAINTENANCE_IN_PROGRESS);
            }
        }
        $this->sync->requireSync(null, $this->dbDir, 'dir');
        $this->clearMaintenanceMarks(array_column($journal['targets'], 'from'));
        $this->closeJournal();
    }

    private function addStoreKey($keyCheck)
    {
        $this->maintenanceDepth++;
        try {
            return $this->store->withStoreLock(LOCK_EX, function () use ($keyCheck) {
                $journal = $this->readJournal();
                if ($journal !== null) {
                    if ($journal['op'] !== 'register' || $journal['state'] !== 'COMMITTED') {
                        throw new \RuntimeException("noneDB: another maintenance ({$journal['op']}) of the store in {$this->dbDir} is unfinished", \noneDB::MAINTENANCE_IN_PROGRESS);
                    }
                    return ['storeManifest' => $this->applyCommittedJournal($journal)];
                }
                $store = $this->store->loadStoreRecord();
                if ($store === null || !in_array($this->store->keyCheck(), $store['keys'], true)) {
                    throw new \RuntimeException("noneDB: the registered key is not registered for the store in {$this->dbDir}", \noneDB::KEY_NOT_REGISTERED);
                }
                if (in_array($keyCheck, $store['keys'], true)) {
                    return ['storeManifest' => $store];
                }
                $this->settleTransactions();
                $target = $store;
                $target['keys'][] = $keyCheck;
                sort($target['keys'], SORT_STRING);
                $target['seq'] = $store['seq'] + 1;
                $journal = ['op' => 'register', 'id' => bin2hex(random_bytes(8)), 'state' => 'COMMITTED', 'store' => $target, 'clear' => []];
                $this->writeJournal($journal);
                return ['storeManifest' => $this->applyCommittedJournal($journal)];
            }, true);
        } finally {
            $this->maintenanceDepth--;
        }
    }

    private function rebuildStoreRecord(array $keys, array $options)
    {
        $this->maintenanceDepth++;
        try {
            return $this->store->withStoreLock(LOCK_EX, function () use ($keys, $options) {
                $journal = $this->readJournal();
                if ($journal !== null) {
                    if ($journal['op'] !== 'repair-store' || $journal['state'] !== 'COMMITTED') {
                        throw new \RuntimeException("noneDB: another maintenance ({$journal['op']}) of the store in {$this->dbDir} is unfinished", \noneDB::MAINTENANCE_IN_PROGRESS);
                    }
                    $store = $this->applyCommittedJournal($journal);
                    return ['mode' => $journal['mode'], 'complete' => $journal['mode'] === 'manifest', 'storeManifest' => $store];
                }
                [, $copy1] = $this->store->readStoreCopy('STORE');
                [, $copy2] = $this->store->readStoreCopy('STORE.2');
                if ($copy1 !== null || $copy2 !== null) {
                    throw new \RuntimeException("noneDB: a valid store record exists in {$this->dbDir}; it is repaired automatically, repairStore() is only for two invalid copies", \noneDB::FORMAT_DAMAGED);
                }

                $unattributed = [];
                foreach (@scandir($this->dbDir) ?: [] as $entry) {
                    if (preg_match('/^([0-9a-f]{32})\.ndb4$/', $entry, $m) !== 1 || is_link($this->dbDir . $entry)) {
                        continue;
                    }
                    $format = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($this->dbDir . $entry . '/FORMAT'), 'database');
                    $owned = false;
                    foreach ($keys as $key) {
                        if (is_array($format) && is_string($format['name'] ?? null) && \noneDB\Internal\Storage\StoreRecord::locatorOf($format['name'], $key) === $m[1]) {
                            $owned = true;
                            break;
                        }
                    }
                    if (!$owned) {
                        $unattributed[] = $entry;
                    }
                }
                if (!empty($unattributed)) {
                    throw new \RuntimeException("noneDB: these databases belong to none of the given keys: " . implode(', ', $unattributed) . "; give every key of the store", \noneDB::FORMAT_DAMAGED);
                }
                $keyChecks = array_map([\noneDB\Internal\Storage\StoreRecord::class, 'keyCheckOf'], $keys);
                if (isset($options['manifest'])) {


                    $source = $options['manifest'];
                    $raw = is_array($source) ? json_encode($source, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n"
                        : (is_string($source) ? @file_get_contents($source) : false);
                    $manifest = \noneDB\Internal\Storage\StoreRecord::openRecord($raw, 'store');
                    if ($manifest === null || ($manifest['storageFormat'] ?? null) !== \noneDB::STORAGE_FORMAT || !is_array($manifest['keys'] ?? null)
                        || !is_int($manifest['seq'] ?? null) || !is_string($manifest['storeId'] ?? null)) {
                        throw new \RuntimeException('noneDB: the store manifest' . (is_string($source) ? " {$source}" : '') . ' is not a valid store record', \noneDB::FORMAT_DAMAGED);
                    }
                    $mode = 'manifest';
                    $store = $manifest;
                    $store['keys'] = array_values(array_unique(array_merge($manifest['keys'], $keyChecks)));
                    $store['seq'] = (int)$manifest['seq'] + 1;
                } elseif (!empty($options['confirmManualRebuild'])) {
                    $mode = 'manual';
                    $store = ['magic' => 'NONEDB4', 'kind' => 'store', 'storageFormat' => \noneDB::STORAGE_FORMAT, 'storeId' => \noneDB\Internal\Storage\StoreRecord::uuid4(),
                        'seq' => 1, 'keys' => array_values(array_unique($keyChecks))];
                } else {
                    throw new \RuntimeException("noneDB: without a verified store manifest the record can only be rebuilt by hand: pass ['confirmManualRebuild' => true] (keys without databases that were registered are not restored)", \noneDB::FORMAT_DAMAGED);
                }
                sort($store['keys'], SORT_STRING);
                unset($store['checksum']);
                $journal = ['op' => 'repair-store', 'id' => bin2hex(random_bytes(8)), 'state' => 'COMMITTED', 'mode' => $mode, 'store' => $store, 'clear' => []];
                $this->writeJournal($journal);
                $store = $this->applyCommittedJournal($journal);
                $this->store->logStoreEvent(['action' => $mode === 'manual' ? 'manual-store-rebuild' : 'store-restored-from-manifest', 'keys' => count($store['keys'])]);
                return ['mode' => $mode, 'complete' => $mode === 'manifest', 'storeManifest' => $store];
            }, true);
        } finally {
            $this->maintenanceDepth--;
        }
    }
}
}
namespace noneDB\Internal\Maintenance {

use function array_keys, clearstatcache, count, file_exists, filesize, intdiv, max;




final class Maintenance
{

    private $k;

    private $rt;

    private $bufferCountLimit;
    private $bufferEnabled;
    private $bufferFlushInterval;
    private $bufferSizeLimit;
    private $shardSize;
    private $shardingEnabled;
    private $lockRegistry;
    private $buffer;
    private $cache;
    private $checkpoints;
    private $compaction;
    private $db;
    private $fieldIndex;
    private $globalFieldIndex;
    private $io;
    private $layout;
    private $layoutSwitch;
    private $locks;
    private $rtree;
    private $scope;
    private $segments;
    private $shardMeta;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->cache, $this->checkpoints, $this->compaction, $this->db, $this->fieldIndex, $this->globalFieldIndex, $this->io, $this->layout, $this->layoutSwitch, $this->locks, $this->rtree, $this->scope, $this->segments, $this->shardMeta);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->bufferCountLimit = &$k->bufferCountLimit;
        $this->bufferEnabled = &$k->bufferEnabled;
        $this->bufferFlushInterval = &$k->bufferFlushInterval;
        $this->bufferSizeLimit = &$k->bufferSizeLimit;
        $this->shardSize = &$k->shardSize;
        $this->shardingEnabled = &$k->shardingEnabled;
        $this->lockRegistry = &$this->rt->lockRegistry;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->cache = null;
        $this->checkpoints = null;
        $this->compaction = null;
        $this->db = null;
        $this->fieldIndex = null;
        $this->globalFieldIndex = null;
        $this->io = null;
        $this->layout = null;
        $this->layoutSwitch = null;
        $this->locks = null;
        $this->rtree = null;
        $this->scope = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->k = null;
        $this->rt = null;
    }










    public function flush($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            return $this->flushUnlocked($dbname);
        }, 'flush');
    }

    private function flushUnlocked($dbname)
    {
        $flushed = $this->buffer->flushPendingBuffers($dbname);
        return ['success' => true, 'flushed' => $flushed, 'error' => null];
    }





    public function flushAllBuffers()
    {
        $names = [];
        if (!empty($this->lockRegistry)) {
            return ['databases' => 0, 'flushed' => 0];
        }
        foreach ($this->db->getDBs(false) as $dbname) {
            $buffered = $this->locks->withLock($dbname, false, function () use ($dbname) {
                return $this->buffer->hasBuffer($this->buffer->getBufferPath($dbname)) || !empty($this->buffer->flushingFiles($dbname));
            });
            if ($buffered) {
                $names[$dbname] = true;
            }
        }
        $total = 0;
        foreach (array_keys($names) as $dbname) {
            $result = $this->flush((string)$dbname);
            $total += $result['flushed'];
        }
        return ['databases' => count($names), 'flushed' => $total];
    }






    public function getBufferInfo($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        $fn = function () use ($dbname) {
            return $this->getBufferInfoUnlocked($dbname);
        };
        return $this->locks->withLock($dbname, false, $fn);
    }

    private function getBufferInfoUnlocked($dbname)
    {
        $info = [
            'enabled' => $this->bufferEnabled,
            'sizeLimit' => $this->bufferSizeLimit,
            'countLimit' => $this->bufferCountLimit,
            'flushInterval' => $this->bufferFlushInterval,
            'buffers' => []
        ];
        $describe = function ($path) {
            clearstatcache(true, $path);
            $exists = file_exists($path) && filesize($path) > 0;
            return [
                'exists' => $exists,
                'size' => $exists ? (int)filesize($path) : 0,
                'records' => $exists ? $this->buffer->getBufferRecordCount($path) : 0
            ];
        };
        $info['buffers']['main'] = $describe($this->buffer->getBufferPath($dbname));
        return $info;
    }





    public function enableBuffering($enable = true)
    {
        $this->bufferEnabled = (bool)$enable;
    }





    public function isBufferingEnabled()
    {
        return $this->bufferEnabled;
    }





    public function setBufferSizeLimit($bytes)
    {
        $this->bufferSizeLimit = max(1024, (int)$bytes);
    }





    public function setBufferFlushInterval($seconds)
    {
        $this->bufferFlushInterval = max(0, (int)$seconds);
    }





    public function setBufferCountLimit($count)
    {
        $this->bufferCountLimit = max(10, (int)$count);
    }







    public function compact($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            $this->scope->refuseInUncommittedWrite($dbname, 'compact');
            return $this->compactUnlocked($dbname);
        }, 'compact');
    }

    private function compactUnlocked($dbname)
    {
        $result = array("success" => false, "freedSlots" => 0);
        $this->buffer->flushPendingBuffers($dbname);
        if (!$this->segments->dbExists($dbname)) {
            $result['status'] = 'database_not_found';
            return $result;
        }

        $sharded = $this->segments->isSharded($dbname);
        $freed = 0;
        if ($sharded) {
            $meta = $this->shardMeta->getCachedMeta($dbname, true);
            $freed = (int)($meta['deletedCount'] ?? 0);
        }
        $total = 0;
        foreach ($this->segments->listSegments($dbname) as $segment) {
            $compacted = $this->compaction->compactJsonl($dbname, $segment);
            if (!$sharded) {
                $freed += $compacted['freed'];
            }
            $total += $compacted['compacted'];
            $this->cache->evictBetweenSegments();
        }
        if ($sharded) {
            $this->removeEmptyShards($dbname);
            $meta = $this->shardMeta->getCachedMeta($dbname, true);
            foreach ($meta['shards'] as $i => $shard) {
                $meta['shards'][$i]['deleted'] = 0;
            }
            $meta['deletedCount'] = 0;
            $meta['totalRecords'] = $total;
            $this->shardMeta->writeMeta($dbname, $meta);
        }

        $result['success'] = true;
        $result['freedSlots'] = $freed;
        $result['totalRecords'] = $total;
        $result['sharded'] = $sharded;
        if ($sharded) {
            $result['newShardCount'] = count($this->segments->listSegments($dbname));
        }
        return $result;
    }





    private function removeEmptyShards($dbname)
    {
        $meta = $this->shardMeta->getCachedMeta($dbname, true);
        if ($meta === null || count($meta['shards']) < 2) {
            return;
        }
        $lastShard = intdiv(max(0, (int)$meta['nextKey'] - 1), (int)$meta['shardSize']);
        $kept = [];
        $removed = [];
        $done = false;
        foreach ($meta['shards'] as $shard) {
            if ($done) {
                $this->cache->evictBetweenSegments();
            }
            $done = true;
            $shardId = (int)$shard['id'];
            $index = $this->checkpoints->readJsonlIndex($dbname, $shardId);
            if ($shardId !== $lastShard && ($index === null || \noneDB\Internal\Storage\KeyIndex::count($index) === 0)) {
                $removed[] = $shardId;
            } else {
                $kept[] = $shard;
            }
        }
        if (empty($removed)) {
            return;
        }
        $meta['shards'] = $kept;

        $this->shardMeta->writeMeta($dbname, $meta, true);

        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        $this->locks->bumpEpoch($dbname);
        foreach ($removed as $shardId) {
            $dataPath = $this->segments->getShardPath($dbname, $shardId);
            foreach ($manifest['fields'] as $field) {
                $this->fieldIndex->deleteFieldIndexFile($dbname, $field, $shardId);
            }
            $this->rtree->removeSpatialShardFiles($dbname, $shardId);
            $this->io->fsUnlink(\noneDB\Internal\Storage\Checkpoints::ckptPath($dataPath));
            $this->io->fsUnlink($dataPath);
        }

        $this->cache->forgetShards($dbname, $removed);


        foreach ($manifest['fields'] as $field) {
            $this->globalFieldIndex->rebuildGlobalFieldIndex($dbname, $field);
        }


        foreach ($manifest['spatial'] as $field) {
            $this->rtree->dropGlobalSpatialIndex($dbname, $field);
        }
    }





    public function convertToSharded($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            $this->scope->refuseInUncommittedWrite($dbname, 'convertToSharded');
            return $this->convertToShardedUnlocked($dbname);
        }, 'convertToSharded');
    }

    private function convertToShardedUnlocked($dbname)
    {
        if ($this->segments->isSharded($dbname)) {
            return array("success" => true, "status" => "already_sharded");
        }
        $this->buffer->flushPendingBuffers($dbname);
        if ($this->segments->isSharded($dbname)) {
            return array("success" => true, "status" => "converted");
        }
        $dataPath = $this->segments->getDataPath($dbname);
        clearstatcache(true, $dataPath);
        if (!file_exists($dataPath)) {
            return array("success" => false, "status" => "database_not_found");
        }
        if ($this->layoutSwitch->convertToSharded($dbname)) {
            return array("success" => true, "status" => "converted");
        }
        return array("success" => false, "status" => "conversion_failed");
    }





    public function isShardingEnabled()
    {
        return $this->shardingEnabled;
    }





    public function getShardSize()
    {
        return $this->shardSize;
    }
}
}
namespace noneDB\Internal\Query {

use function abs, is_finite, is_float, is_int, is_numeric, is_string;








final class Accumulator
{

    public $count = 0;

    private $int = 0;

    private $float = false;

    private $sum = 0.0;
    private $compensation = 0.0;





    public static function number($value)
    {
        if (is_string($value)) {
            if (!is_numeric($value)) {
                return null;
            }
            $value += 0;
        }
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }
        return null;
    }




    public function add($value): void
    {
        if (!is_int($value)) {
            $value = self::number($value);
            if ($value === null) {
                return;
            }
        }
        if (is_int($value)) {
            $sum = $this->int + $value;
            if (is_int($sum)) {
                $this->int = $sum;
            } else {

                $this->addFloat((float)$this->int);
                $this->addFloat((float)$value);
                $this->int = 0;
                $this->float = true;
            }
        } else {
            $this->addFloat($value);
            $this->float = true;
        }
        $this->count++;
    }

    private function addFloat(float $value): void
    {
        $total = $this->sum + $value;
        if (abs($this->sum) >= abs($value)) {
            $this->compensation += ($this->sum - $total) + $value;
        } else {
            $this->compensation += ($value - $total) + $this->sum;
        }
        $this->sum = $total;
    }





    public function sum(): int|float
    {
        if (!$this->float) {
            return $this->int;
        }
        $copy = clone $this;
        $copy->addFloat((float)$this->int);
        return $copy->sum + $copy->compensation;
    }




    public function avg(): float
    {
        return $this->count === 0 ? 0.0 : $this->sum() / $this->count;
    }
}
}
namespace noneDB\Internal\Query {




final class Aggregation
{

    private $k;

    private $rt;

    private $layout;
    private $locks;
    private $planner;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->layout, $this->locks, $this->planner);
    }





    public function bind(): void
    {
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->layout = null;
        $this->locks = null;
        $this->planner = null;
        $this->k = null;
        $this->rt = null;
    }












    public function sum($dbname, $field, $filter = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $filter) {
            return $this->sumUnlocked($dbname, $field, $filter);
        });
    }

    private function sumUnlocked($dbname, $field, $filter = 0)
    {
        return $this->total($dbname, $field, $filter)->sum();
    }




    private function total($dbname, $field, $filter)
    {
        $total = new Accumulator();
        $this->planner->eachMatch($dbname, $filter, function (array $records) use ($field, $total) {
            foreach ($records as $record) {
                $total->add(Values::fieldValue($record, $field));
            }
        }, true);
        return $total;
    }








    public function avg($dbname, $field, $filter = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $filter) {
            return $this->avgUnlocked($dbname, $field, $filter);
        });
    }

    private function avgUnlocked($dbname, $field, $filter = 0)
    {
        return $this->total($dbname, $field, $filter)->avg();
    }








    public function min($dbname, $field, $filter = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $filter) {
            return $this->minUnlocked($dbname, $field, $filter);
        });
    }

    private function minUnlocked($dbname, $field, $filter = 0)
    {

        $min = null;
        $this->planner->eachMatch($dbname, $filter, function (array $records) use ($field, &$min) {
            foreach ($records as $record) {
                $value = Values::fieldValue($record, $field);
                if ($value !== null && ($min === null || Values::compareSortValues($value, $min) < 0)) {
                    $min = $value;
                }
            }
        }, true);
        return $min;
    }








    public function max($dbname, $field, $filter = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $filter) {
            return $this->maxUnlocked($dbname, $field, $filter);
        });
    }

    private function maxUnlocked($dbname, $field, $filter = 0)
    {
        $max = null;
        $this->planner->eachMatch($dbname, $filter, function (array $records) use ($field, &$max) {
            foreach ($records as $record) {
                $value = Values::fieldValue($record, $field);
                if ($value !== null && ($max === null || Values::compareSortValues($value, $max) > 0)) {
                    $max = $value;
                }
            }
        }, true);
        return $max;
    }
}
}
namespace noneDB\Internal\Query {

use noneDB\Internal\Storage\Segments;

use function array_chunk, array_fill_keys, array_flip, array_key_exists, array_values, count, is_array, is_int, is_string, preg_match,
sort;




final class FindFilter
{

    private $k;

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





    public function bind(): void
    {
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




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







    public function normalizeFilter($filter)
    {
        if ($filter === null || is_int($filter)) {
            return [];
        }
        return is_array($filter) ? $filter : null;
    }









    public static function normalizeKeyFilter($value)
    {
        $values = is_array($value) ? $value : [$value];
        $keys = [];
        foreach ($values as $v) {
            if (is_int($v)) {
                $k = $v;
            } elseif (is_string($v) && preg_match('/\A(0|[1-9][0-9]*)\z/', $v)) {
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





    public static function hasKeyList(array $filters)
    {
        return array_key_exists('key', $filters) && (!is_array($filters['key']) || !Matcher::isOperatorSpec($filters['key']));
    }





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










    public function segmentMatches($dbname, array $filters)
    {
        if (array_key_exists('key', $filters) && self::hasKeyList($filters)) {
            return $this->keyListMatches($dbname, $filters);
        }
        [$plain, $conditions] = Matcher::compileFacade($filters);
        return $conditions === [] ? $this->plainMatches($dbname, $plain) : $this->plannedMatches($dbname, $filters, $plain, $conditions);
    }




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
        $done = false;
        foreach ($bySegment as $segment => $keys) {
            if ($done) {
                $this->cache->evictBetweenSegments();
            }
            $done = true;
            $segment = $segment === '' ? null : (int)$segment;
            foreach (array_chunk($keys, \noneDB\Internal\Storage\RecordIO::BATCH) as $chunk) {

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






    private function plainMatches($dbname, array $plain)
    {
        $files = $this->segments->files($dbname, Segments::INDEXES | Segments::SHARDS);
        if (($files & (Segments::INDEXES << 1)) === 0) {

            $targets = null;
            $usable = [];
        } else {

            $targets = ($files & (Segments::SHARDS << 1)) !== 0 ? $this->globalFieldIndex->targetShardsFromGlobalIndex($dbname, $plain) : null;
            if ($targets === []) {
                return;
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
                $batch = null;
                if (!empty($matches)) {
                    yield $segment => $matches;
                }
            }
            unset($batch);
            $done = true;
        }
    }





    private function plannedMatches($dbname, array $filters, array $plain, array $conditions)
    {
        $plan = Planner::groupPlan($filters);

        $shards = $this->planner->planShards($dbname, $plan);
        if ($shards === []) {
            return;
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
                $batch = null;
                if (!empty($matches)) {
                    yield $segment => $matches;
                }
            }
            unset($batch);
            $done = true;
        }
    }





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
}
namespace noneDB\Internal\Query {

use function array_flip, array_is_list, array_key_exists, array_keys, array_values, count, implode, in_array, is_array,
is_bool, is_finite, is_float, is_int, is_scalar, is_string, preg_match, preg_replace, stripos, strpos, var_export;




final class Matcher
{
    public const OPERATORS = ['$gt', '$gte', '$lt', '$lte', '$ne', '$eq', '$in', '$nin', '$exists', '$like', '$regex', '$contains',
        '$all', '$size', '$elemMatch', '$type', '$mod', '$not'];





    public static function isOperatorSpec($value): bool
    {
        if (!is_array($value) || empty($value)) {
            return false;
        }
        $operators = 0;
        foreach (array_keys($value) as $key) {
            if (is_string($key) && $key !== '' && $key[0] === '$') {
                $operators++;
            }
        }
        if ($operators > 0 && $operators !== count($value)) {
            throw new \InvalidArgumentException('noneDB: a filter value cannot mix operators ($gt, $in, ...) with plain keys');
        }
        return $operators > 0;
    }


    private const LOGICAL = ['$or' => '#or', '$and' => '#and', '$nor' => '#nor'];







    public static function compileGroups(array $groups): array
    {
        $compiled = [];
        foreach ($groups as $group) {
            $compiled[] = self::compileFilter($group);
        }
        return $compiled;
    }







    public static function compileFilter(array $filter): array
    {
        $conditions = [];
        foreach ($filter as $field => $value) {
            $field = (string)$field;
            if (isset(self::LOGICAL[$field])) {
                $conditions[] = ['', self::LOGICAL[$field], self::compileFilterList($field, $value)];
            } elseif (self::isOperatorSpec($value)) {
                foreach ($value as $operator => $operand) {
                    $conditions[] = [$field, $operator, self::compileOperand($operator, $operand)];
                }
            } elseif ($field === 'key') {

                $conditions[] = ['key', '#keys', array_flip(FindFilter::normalizeKeyFilter($value))];
            } elseif (Values::pathSegments($field) !== null) {
                $conditions[] = [$field, '#path', $value];
            } else {
                $conditions[] = [$field, null, $value];
            }
        }
        return $conditions;
    }






    public static function checkFilter(array $filter): void
    {
        foreach ($filter as $field => $value) {
            if (isset(self::LOGICAL[$field]) || (is_array($value) && self::isOperatorSpec($value))) {
                self::compileFilter([$field => $value]);
            }
        }
    }




    private static function compileFilterList(string $operator, $filters): array
    {
        if (!is_array($filters) || $filters === [] || !array_is_list($filters)) {
            throw new \InvalidArgumentException("noneDB: {$operator} needs a non-empty list of filters");
        }
        $compiled = [];
        foreach ($filters as $filter) {
            if (!is_array($filter)) {
                throw new \InvalidArgumentException("noneDB: {$operator} needs a non-empty list of filters");
            }
            $compiled[] = self::compileFilter($filter);
        }
        return $compiled;
    }






    public static function compileFacade(array $filter): array
    {


        foreach ($filter as $field => $value) {
            if (is_array($value) || $field === 'key' || isset(self::LOGICAL[$field]) || strpos((string)$field, '.') !== false) {
                $plain = [];
                $conditions = [];
                foreach (self::compileFilter($filter) as $condition) {
                    if ($condition[1] === null) {
                        $plain[$condition[0]] = $condition[2];
                    } else {
                        $conditions[] = $condition;
                    }
                }
                return [$plain, $conditions];
            }
        }
        return [$filter, []];
    }




    public static function matches(array $record, array $compiled): bool
    {
        foreach ($compiled[0] as $field => $value) {
            if (!array_key_exists($field, $record) || $record[$field] !== $value) {
                return false;
            }
        }
        return $compiled[1] === [] || self::matchesGroup($record, $compiled[1]);
    }

    private static function compileOperand(string $operator, $operand)
    {
        switch ($operator) {
            case '$in':
            case '$nin':
                if (!is_array($operand)) {
                    throw new \InvalidArgumentException("noneDB: {$operator} needs an array");
                }
                return self::membership($operand);
            case '$like':
                return self::likeSpec($operand);
            case '$regex':
                return self::regexOperand($operand);
            case '$gt':
            case '$gte':
            case '$lt':
            case '$lte':
            case '$ne':
            case '$eq':
            case '$exists':
            case '$contains':
                return $operand;
            case '$all':
                if (!is_array($operand)) {
                    throw new \InvalidArgumentException('noneDB: $all needs an array');
                }
                return array_values($operand);
            case '$size':
                if (!is_int($operand) || $operand < 0) {
                    throw new \InvalidArgumentException('noneDB: $size needs a whole number of at least 0');
                }
                return $operand;
            case '$elemMatch':
                if (!is_array($operand) || $operand === []) {
                    throw new \InvalidArgumentException('noneDB: $elemMatch needs a filter or operators');
                }

                return self::isOperatorSpec($operand) ? ['ops', self::compileSpec($operand)] : ['filter', self::compileFilter($operand)];
            case '$type':
                $types = is_array($operand) ? $operand : [$operand];
                if ($types === [] || !array_is_list($types)) {
                    throw new \InvalidArgumentException('noneDB: $type needs a type name or a list of them');
                }
                foreach ($types as $type) {
                    if (!in_array($type, Values::TYPES, true)) {
                        throw new \InvalidArgumentException('noneDB: unknown $type ' . var_export($type, true) . ' (the types are: ' . implode(', ', Values::TYPES) . ')');
                    }
                }
                return $types;
            case '$mod':
                if (!is_array($operand) || !array_is_list($operand) || count($operand) !== 2 || !is_int($operand[0]) || !is_int($operand[1]) || $operand[0] === 0) {
                    throw new \InvalidArgumentException('noneDB: $mod needs [divisor, remainder]: two whole numbers, the divisor not 0');
                }
                return $operand;
            case '$not':
                if (!self::isOperatorSpec($operand)) {
                    throw new \InvalidArgumentException('noneDB: $not needs operators (such as [\'$gt\' => 5])');
                }
                return self::compileSpec($operand);
            default:
                throw new \InvalidArgumentException("noneDB: unknown operator '{$operator}' (supported: " . implode(', ', self::OPERATORS) . ')');
        }
    }




    private static function compileSpec(array $spec): array
    {
        $compiled = [];
        foreach ($spec as $operator => $operand) {
            $compiled[] = [$operator, self::compileOperand($operator, $operand)];
        }
        return $compiled;
    }




    private static function matchesSpec(array $record, string $field, array $spec): bool
    {
        foreach ($spec as [$operator, $operand]) {
            if (!self::matchesOperator($record, $field, $operator, $operand)) {
                return false;
            }
        }
        return true;
    }





    public static function matchesGroup(array $record, array $conditions): bool
    {
        foreach ($conditions as [$field, $operator, $operand]) {
            if ($operator === null) {
                if (!array_key_exists($field, $record) || $record[$field] !== $operand) {
                    return false;
                }
            } elseif ($operator === '#keys') {
                if (!isset($record['key']) || !is_int($record['key']) || !isset($operand[$record['key']])) {
                    return false;
                }
            } elseif ($operator === '#path') {
                if (Values::fieldValue($record, $field, $has) !== $operand || !$has) {
                    return false;
                }
            } elseif ($operator === '#or') {
                foreach ($operand as $filter) {
                    if (self::matchesGroup($record, $filter)) {
                        continue 2;
                    }
                }
                return false;
            } elseif ($operator === '#and') {
                foreach ($operand as $filter) {
                    if (!self::matchesGroup($record, $filter)) {
                        return false;
                    }
                }
            } elseif ($operator === '#nor') {
                foreach ($operand as $filter) {
                    if (self::matchesGroup($record, $filter)) {
                        return false;
                    }
                }
            } elseif (!self::matchesOperator($record, $field, $operator, $operand)) {
                return false;
            }
        }
        return true;
    }






    public static function matchesWhereLogic(array $record, array $where, array $orWhere): bool
    {
        if (!empty($where)) {
            $all = true;
            foreach ($where as $conditions) {
                if (!self::matchesGroup($record, $conditions)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return true;
            }
        }
        foreach ($orWhere as $conditions) {
            if (self::matchesGroup($record, $conditions)) {
                return true;
            }
        }
        return false;
    }




    public static function likeSpec($pattern): array
    {
        if (!is_scalar($pattern)) {
            throw new \InvalidArgumentException('noneDB: like pattern must be a string');
        }
        return Values::compileLike((string)$pattern);
    }




    private static function regexOperand($pattern): string
    {
        if (!is_string($pattern) || $pattern === '') {
            throw new \InvalidArgumentException('noneDB: $regex needs a non-empty string pattern');
        }


        $body = preg_replace('/\\\\.(*SKIP)(*FAIL)|~/s', '\\~', $pattern);
        $regex = '~' . $body . '~i' . (preg_match('//u', $pattern) === 1 ? 'u' : '');
        if (@preg_match($regex, '') === false) {
            throw new \InvalidArgumentException("noneDB: invalid \$regex pattern '{$pattern}'");
        }
        return $regex;
    }




    private static function matchesOperator(array $record, string $field, string $operator, $operand): bool
    {
        if (array_key_exists($field, $record)) {
            $hasField = true;
            $fieldValue = $record[$field];
        } else {
            $fieldValue = Values::fieldValue($record, $field, $hasField);
        }

        switch ($operator) {
            case '$gt':
                $c = $hasField ? Values::compareValues($fieldValue, $operand) : null;
                return $c !== null && $c > 0;
            case '$gte':
                $c = $hasField ? Values::compareValues($fieldValue, $operand) : null;
                return $c !== null && $c >= 0;
            case '$lt':
                $c = $hasField ? Values::compareValues($fieldValue, $operand) : null;
                return $c !== null && $c < 0;
            case '$lte':
                $c = $hasField ? Values::compareValues($fieldValue, $operand) : null;
                return $c !== null && $c <= 0;
            case '$ne':
                return !$hasField || $fieldValue !== $operand;
            case '$eq':
                return $hasField && $fieldValue === $operand;
            case '$in':
                return $hasField && self::isMember($fieldValue, $operand);
            case '$nin':
                return !$hasField || !self::isMember($fieldValue, $operand);
            case '$exists':
                return $operand ? $hasField : !$hasField;
            case '$like':
                if (!$hasField || !is_scalar($fieldValue) || is_bool($fieldValue)) {
                    return false;
                }
                return Values::likeMatch($operand, (string)$fieldValue);
            case '$regex':
                if (!$hasField || !is_scalar($fieldValue) || is_bool($fieldValue)) {
                    return false;
                }
                return Values::regexMatch($operand, (string)$fieldValue);
            case '$contains':
                if (!$hasField) {
                    return false;
                }
                if (is_array($fieldValue)) {
                    return in_array($operand, $fieldValue, true);
                }
                if (is_string($fieldValue) && is_scalar($operand) && !is_bool($operand)) {
                    return (string)$operand === '' || strpos($fieldValue, (string)$operand) !== false;
                }
                return false;
            case '$all':
                if (!is_array($fieldValue) || $operand === []) {
                    return false;
                }
                foreach ($operand as $item) {
                    if (!in_array($item, $fieldValue, true)) {
                        return false;
                    }
                }
                return true;
            case '$size':
                return is_array($fieldValue) && count($fieldValue) === $operand;
            case '$elemMatch':
                if (!is_array($fieldValue)) {
                    return false;
                }
                foreach ($fieldValue as $element) {
                    if ($operand[0] === 'ops' ? self::matchesSpec(['#' => $element], '#', $operand[1])
                        : is_array($element) && self::matchesGroup($element, $operand[1])) {
                        return true;
                    }
                }
                return false;
            case '$type':
                return $hasField && Values::hasType($fieldValue, $operand);
            case '$mod':

                if (is_float($fieldValue) && is_finite($fieldValue) && $fieldValue >= -9.2233720368547758E18 && $fieldValue < 9.2233720368547758E18) {
                    $fieldValue = (int)$fieldValue;
                }
                return is_int($fieldValue) && ($operand[0] === -1 ? 0 : $fieldValue % $operand[0]) === $operand[1];
            case '$not':
                return !self::matchesSpec($record, $field, $operand);
            default:
                throw new \InvalidArgumentException("noneDB: unknown operator '{$operator}' (supported: " . implode(', ', self::OPERATORS) . ')');
        }
    }






    public static function membership(array $values)
    {
        if (count($values) <= 8) {
            return $values;
        }
        $set = [];
        foreach ($values as $value) {
            $set[Values::valueKey($value)] = true;
        }
        return (object)['set' => $set];
    }

    public static function isMember($value, $membership): bool
    {
        if ($membership instanceof \stdClass) {
            return isset($membership->set[Values::valueKey($value)]);
        }
        return in_array($value, $membership, true);
    }




    public static function containsIgnoreCase(string $haystack, string $needle): bool
    {
        if (Values::hasMbstring() && preg_match('//u', $haystack) === 1 && preg_match('//u', $needle) === 1) {
            return strpos(Values::foldCase($haystack), Values::foldCase($needle)) !== false;
        }
        return stripos($haystack, $needle) !== false;
    }
}
}
namespace noneDB\Internal\Query {

use function array_fill_keys, array_flip, array_intersect_key, array_key_exists, array_keys, array_slice,
array_values, count, in_array, intdiv, is_array, is_object, is_scalar, max, min, range, sort;

use const PHP_INT_MIN, SORT_NUMERIC;




final class Planner
{

    private $k;

    private $rt;

    private $autoCreateDB;
    private $fieldIndexEnabled;
    private $noWrites;
    private $cache;
    private $checkpoints;
    private $fieldIndex;
    private $findFilter;
    private $globalFieldIndex;
    private $locks;
    private $records;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->fieldIndex, $this->findFilter, $this->globalFieldIndex, $this->locks, $this->records, $this->segments);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->fieldIndexEnabled = &$k->fieldIndexEnabled;
        $this->noWrites = &$this->rt->noWrites;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->checkpoints = null;
        $this->fieldIndex = null;
        $this->findFilter = null;
        $this->globalFieldIndex = null;
        $this->locks = null;
        $this->records = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }

















    public static function groupPlan(array $group): array
    {

        $and = [];
        foreach ($group as $field => $value) {
            if (is_array($value) || $field === 'key' || $field === '$or' || $field === '$and' || $field === '$nor') {
                $and = null;
                break;
            }
            $and[] = ['eq', (string)$field, $value];
        }
        if ($and !== null) {
            return $and === [] ? ['any'] : (count($and) === 1 ? $and[0] : ['and', $and]);
        }
        $and = [];
        foreach ($group as $field => $value) {
            $field = (string)$field;
            if ($field === '$or' || $field === '$and') {
                $branches = [];
                foreach ((array)$value as $filter) {
                    $branches[] = is_array($filter) ? self::groupPlan($filter) : ['any'];
                }
                $and[] = [$field === '$or' ? 'or' : 'and', $branches];
                continue;
            }
            if ($field === '$nor') {
                continue;
            }
            if (!Matcher::isOperatorSpec($value)) {
                if ($field === 'key') {
                    $and[] = ['keys', FindFilter::normalizeKeyFilter($value)];
                } elseif (!is_array($value)) {
                    $and[] = ['eq', $field, $value];
                }
                continue;
            }
            foreach ($value as $operator => $operand) {
                if ($operator === '$eq' && !is_array($operand)) {
                    $and[] = $field === 'key' ? ['keys', FindFilter::normalizeKeyFilter($operand)] : ['eq', $field, $operand];
                } elseif ($operator === '$in' && is_array($operand)) {
                    $and[] = $field === 'key' ? ['keys', FindFilter::normalizeKeyFilter(array_values($operand))] : self::inPlan($field, $operand);
                } elseif (in_array($operator, ['$gt', '$gte', '$lt', '$lte'], true) && $field !== 'key' && !is_array($operand)) {
                    $and[] = ['range', $field, $operator, $operand];
                }

            }
        }
        return self::simplifyPlan(['and', $and]);
    }




    public static function inPlan(string $field, array $values): array
    {
        foreach ($values as $value) {
            if (is_array($value) || is_object($value)) {
                return ['any'];
            }
        }
        return ['in', $field, array_values($values)];
    }




    public static function simplifyPlan(array $node): array
    {
        if ($node[0] !== 'and' && $node[0] !== 'or') {
            return $node;
        }
        $children = [];
        foreach ($node[1] as $child) {
            $child = self::simplifyPlan($child);
            if ($child[0] === 'any') {
                if ($node[0] === 'or') {
                    return ['any'];
                }
                continue;
            }
            $children[] = $child;
        }
        if (empty($children)) {
            return ['any'];
        }
        return count($children) === 1 ? $children[0] : [$node[0], $children];
    }






    public function resolvePlan($dbname, array $node): array
    {
        switch ($node[0]) {
            case 'eq':
                return $this->fieldIndexEnabled && (is_scalar($node[2]) || $node[2] === null) && $this->fieldIndex->isFieldIndexed($dbname, $node[1])
                    ? ['eq', $node[1], $node[2], true] : ['any'];
            case 'in':
                return $this->fieldIndexEnabled && $this->fieldIndex->isFieldIndexed($dbname, $node[1]) ? ['in', $node[1], $node[2], true] : ['any'];
            case 'and':
            case 'or':
                $children = [];
                foreach ($node[1] as $child) {
                    $children[] = $this->resolvePlan($dbname, $child);
                }
                return self::simplifyPlan([$node[0], $children]);
        }
        return $node;
    }






    public function planCandidates($dbname, $shardId, array $node, $key = null)
    {
        switch ($node[0]) {
            case 'any':
                return null;
            case 'eq':
                if (!isset($node[3]) && (!$this->fieldIndexEnabled || !$this->fieldIndex->isIndexableValue($node[2]) || !$this->fieldIndex->isFieldIndexed($dbname, $node[1]))) {
                    return null;
                }

                return $this->fieldIndex->segmentCandidates($dbname, $shardId, [$node[1] => $node[2]], $key);
            case 'in':
                if (!isset($node[3]) && (!$this->fieldIndexEnabled || !$this->fieldIndex->isFieldIndexed($dbname, $node[1]))) {
                    return null;
                }
                $keys = [];
                foreach ($node[2] as $value) {
                    if (!$this->fieldIndex->isIndexableValue($value)) {
                        return null;
                    }
                    $found = $this->fieldIndex->segmentCandidates($dbname, $shardId, [$node[1] => $value], $key);
                    if ($found === null) {
                        return null;
                    }
                    foreach ($found as $k) {
                        $keys[$k] = $k;
                    }
                }
                return array_values($keys);
            case 'range':
                return $this->fieldIndex->fieldIndexRangeCandidates($dbname, $shardId, $node[1], [$node[2] => $node[3]]);
            case 'keyrange':


                $index = $key ?? $this->checkpoints->readJsonlIndex($dbname, $shardId);
                if ($index === null) {
                    return [];
                }
                $from = $node[1];
                $to = $node[2];
                if ($shardId !== null) {
                    $size = $this->segments->shardSizeOf($dbname);
                    $from = max($from, $shardId * $size);
                    $to = min($to, ($shardId + 1) * $size - 1);
                }
                $keys = [];
                for ($k = $from; $k <= $to; $k++) {
                    if (\noneDB\Internal\Storage\KeyIndex::has($index, $k)) {
                        $keys[] = $k;
                    }
                }
                return $keys;
            case 'keys':
                $index = $this->checkpoints->readJsonlIndex($dbname, $shardId);
                $keys = [];
                foreach ($node[1] as $k) {
                    if ($index !== null && \noneDB\Internal\Storage\KeyIndex::has($index, (int)$k)) {
                        $keys[$k] = $k;
                    }
                }
                return array_values($keys);
            case 'and':
                $result = null;
                foreach ($node[1] as $child) {
                    $found = $this->planCandidates($dbname, $shardId, $child, $key);
                    if ($found === null) {
                        continue;
                    }
                    $result = $result === null ? $found : array_keys(array_intersect_key(array_flip($result), array_flip($found)));
                    if (empty($result)) {
                        return [];
                    }
                }
                return $result;
            case 'or':
                $keys = [];
                foreach ($node[1] as $child) {
                    $found = $this->planCandidates($dbname, $shardId, $child, $key);
                    if ($found === null) {
                        return null;
                    }
                    foreach ($found as $k) {
                        $keys[$k] = $k;
                    }
                }
                return array_values($keys);
        }
        return null;
    }





    public function planShards($dbname, array $node)
    {
        switch ($node[0]) {
            case 'eq':

                $shards = $this->segments->isSharded($dbname) ? $this->globalFieldIndex->targetShardsFromGlobalIndex($dbname, [$node[1] => $node[2]]) : null;
                return $shards === null ? null : array_fill_keys($shards, true);
            case 'in':
                $all = [];
                foreach ($node[2] as $value) {
                    $found = $this->planShards($dbname, ['eq', $node[1], $value]);
                    if ($found === null) {
                        return null;
                    }
                    $all += $found;
                }
                return $all;
            case 'keys':
                if (!$this->segments->isSharded($dbname)) {
                    return null;
                }
                $size = $this->segments->shardSizeOf($dbname);
                $shards = [];
                foreach ($node[1] as $k) {
                    $shards[intdiv($k, $size)] = true;
                }
                return $shards;
            case 'keyrange':
                if (!$this->segments->isSharded($dbname)) {
                    return null;
                }
                $size = $this->segments->shardSizeOf($dbname);
                return array_fill_keys(range(intdiv($node[1], $size), intdiv($node[2], $size)), true);
            case 'and':
                if (!$this->segments->isSharded($dbname)) {
                    return null;
                }
                $result = null;
                foreach ($node[1] as $child) {
                    $found = $this->planShards($dbname, $child);
                    if ($found !== null) {
                        $result = $result === null ? $found : array_intersect_key($result, $found);
                    }
                }
                return $result;
            case 'or':
                if (!$this->segments->isSharded($dbname)) {
                    return null;
                }
                $all = [];
                foreach ($node[1] as $child) {
                    $found = $this->planShards($dbname, $child);
                    if ($found === null) {
                        return null;
                    }
                    $all += $found;
                }
                return $all;
        }
        return null;
    }







    public function scanRecords($dbname, array $plan, callable $visit, $whole = false)
    {
        $stats = ['segments' => 0, 'skipped' => 0, 'indexed' => 0, 'scanned' => 0, 'recordsRead' => 0, 'plan' => []];
        $shards = $this->planShards($dbname, $plan);
        if ($shards === []) {
            return $stats;
        }
        $segments = $this->segments->listSegments($dbname);
        if (empty($segments)) {
            return $stats;
        }
        $plan = $this->resolvePlan($dbname, $plan);
        $done = false;
        foreach ($segments as $segment) {
            if ($done) {
                $this->cache->evictBetweenSegments();
                $done = false;
            }
            $stats['segments']++;
            if ($shards !== null && !isset($shards[$segment])) {
                $stats['skipped']++;
                if (count($stats['plan']) < 50) {
                    $stats['plan'][] = ['segment' => $segment, 'access' => 'skip', 'candidates' => 0];
                }
                continue;
            }
            $keys = $this->planCandidates($dbname, $segment, $plan);
            $access = $keys === null ? 'scan' : 'index';
            if ($keys === null) {
                $stats['scanned']++;
                $index = $this->checkpoints->readJsonlIndex($dbname, $segment);
                $count = $index === null ? 0 : \noneDB\Internal\Storage\KeyIndex::count($index);

                $keys = $whole || $count === 0 ? null : \noneDB\Internal\Storage\KeyIndex::keys($index);
            } else {
                $stats['indexed']++;
                $count = count($keys);
            }
            if (count($stats['plan']) < 50) {
                $stats['plan'][] = ['segment' => $segment, 'access' => $access, 'candidates' => $count];
            }
            if ($count === 0) {
                continue;
            }
            if ($keys === null) {
                foreach ($this->records->eachSegmentBatch($dbname, $segment) as $records) {
                    $stats['recordsRead'] += count($records);
                    if ($visit($records) === false) {
                        return $stats;
                    }
                }
                $done = true;
                continue;
            }


            $previous = PHP_INT_MIN;
            foreach ($keys as $k) {
                if ($k < $previous) {
                    sort($keys, SORT_NUMERIC);
                    break;
                }
                $previous = $k;
            }
            if ($whole) {

                foreach ($this->records->eachSegmentBatch($dbname, $segment, $keys) as $records) {
                    $stats['recordsRead'] += count($records);
                    if ($visit($records) === false) {
                        return $stats;
                    }
                }
                $done = true;
                continue;
            }

            $n = count($keys);
            for ($i = 0, $batch = 32; $i < $n; $i += $batch, $batch = min(4096, $batch * 4)) {
                $records = $this->records->readSegmentRecords($dbname, $segment, $access === 'scan' && $i === 0 && $batch >= $n ? null : array_slice($keys, $i, $batch));
                $stats['recordsRead'] += count($records);
                if (!empty($records) && $visit($records) === false) {
                    return $stats;
                }
            }
            $done = true;
        }
        return $stats;
    }





    public function explainPlan($dbname, array $plan)
    {
        $explain = function () use ($dbname, $plan) {
            $out = ['sharded' => $this->segments->dbExists($dbname) && $this->segments->isSharded($dbname), 'segments' => ['total' => 0, 'skipped' => 0, 'indexed' => 0, 'scanned' => 0],
                'plan' => [], 'estimatedRead' => 0];
            if (!$this->segments->dbExists($dbname)) {
                return $out;
            }
            $shards = $this->planShards($dbname, $plan);
            foreach ($this->segments->listSegments($dbname) as $segment) {
                $out['segments']['total']++;
                if ($shards !== null && !isset($shards[$segment])) {
                    $out['segments']['skipped']++;
                    $entry = ['segment' => $segment, 'access' => 'skip', 'candidates' => 0];
                } else {
                    $keys = $this->planCandidates($dbname, $segment, $plan);
                    if ($keys === null) {
                        $out['segments']['scanned']++;
                        $index = $this->checkpoints->readJsonlIndex($dbname, $segment);
                        $entry = ['segment' => $segment, 'access' => 'scan', 'candidates' => $index === null ? 0 : \noneDB\Internal\Storage\KeyIndex::count($index)];
                    } else {
                        $out['segments']['indexed']++;
                        $entry = ['segment' => $segment, 'access' => 'index', 'candidates' => count($keys)];
                    }
                }
                $out['estimatedRead'] += $entry['candidates'];
                if (count($out['plan']) < 50) {
                    $out['plan'][] = $entry;
                }
                unset($index, $keys);
                $this->cache->evictBetweenSegments();
            }
            $out['planTruncated'] = $out['segments']['total'] > 50;
            return $out;
        };
        $this->noWrites++;
        try {
            return $this->locks->withLock($dbname, false, $explain);
        } finally {
            $this->noWrites--;
        }
    }












    public function eachMatch($dbname, $filter, callable $visit, $whole = false)
    {
        $filters = $this->findFilter->normalizeFilter($filter);
        if ($filters === null) {
            return false;
        }
        $compiled = Matcher::compileFacade($filters);
        if (!$this->segments->dbExists($dbname)) {
            return (bool)$this->autoCreateDB;
        }
        if (FindFilter::hasKeyList($filters)) {
            $records = $this->findFilter->selectRecords($dbname, $filters);
            if (!empty($records)) {
                $visit($records);
            }
            return true;
        }
        [$plain, $conditions] = $compiled;
        $this->scanRecords($dbname, self::groupPlan($filters), empty($filters) ? $visit : function (array $records) use ($plain, $conditions, $visit) {
            $matches = [];
            foreach ($records as $key => $record) {
                foreach ($plain as $field => $value) {
                    if (!array_key_exists($field, $record) || $record[$field] !== $value) {
                        continue 2;
                    }
                }
                if ($conditions !== [] && !Matcher::matchesGroup($record, $conditions)) {
                    continue;
                }
                $matches[$key] = $record;
            }
            return empty($matches) || $visit($matches) !== false;
        }, $whole);
        return true;
    }
}
}
namespace noneDB\Internal\Query {

use function array_column, array_values, count, is_array, is_bool, is_scalar, strtolower,
usort;




final class QueryMethods
{

    private $k;

    private $rt;

    private $checkpoints;
    private $findFilter;
    private $layout;
    private $locks;
    private $planner;
    private $segments;
    private $shardMeta;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->checkpoints, $this->findFilter, $this->layout, $this->locks, $this->planner, $this->segments, $this->shardMeta);
    }





    public function bind(): void
    {
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->checkpoints = null;
        $this->findFilter = null;
        $this->layout = null;
        $this->locks = null;
        $this->planner = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->k = null;
        $this->rt = null;
    }











    public function distinct($dbname, $field)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field) {
            return $this->distinctUnlocked($dbname, $field);
        });
    }

    private function distinctUnlocked($dbname, $field)
    {
        $seen = [];
        $values = [];
        $found = $this->planner->eachMatch($dbname, [], function (array $records) use ($field, &$seen, &$values) {
            \noneDB\Internal\Query\Values::collectUnique($records, $field, $seen, $values);
        }, true);
        return $found ? $values : false;
    }








    public function sort($array, $field, $order = 'asc')
    {
        if (!is_array($array)) {
            return false;
        }
        if (count($array) === 0) {
            return [];
        }
        $desc = strtolower((string)$order) === 'desc';
        $items = [];
        foreach (array_values($array) as $i => $row) {
            $items[] = [Values::sortKey(is_array($row) ? ($row[$field] ?? Values::fieldValue($row, $field)) : null), $i, $row];
        }
        usort($items, function ($a, $b) use ($desc) {
            $result = $a[0] <=> $b[0];
            if ($desc) {
                $result = -$result;
            }
            return $result !== 0 ? $result : $a[1] <=> $b[1];
        });
        return array_column($items, 2);
    }







    public function count($dbname, $filter = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $filter) {
            return $this->countUnlocked($dbname, $filter);
        });
    }

    private function countUnlocked($dbname, $filter = 0)
    {
        $filters = $this->findFilter->normalizeFilter($filter);
        if ($filters === null) {
            return 0;
        }

        if (empty($filters)) {
            return $this->countFast($dbname);
        }
        $count = 0;
        $this->planner->eachMatch($dbname, $filters, function (array $records) use (&$count) {
            $count += count($records);
        }, true);
        return $count;
    }






    public function countFast($dbname)
    {
        if (!$this->segments->dbExists($dbname)) {
            return 0;
        }
        if ($this->segments->isSharded($dbname)) {
            $meta = $this->shardMeta->getCachedMeta($dbname);
            return $meta !== null ? (int)($meta['totalRecords'] ?? 0) : 0;
        }
        $index = $this->checkpoints->readJsonlIndex($dbname, null);
        return $index !== null ? \noneDB\Internal\Storage\KeyIndex::count($index) : 0;
    }








    public function like($dbname, $field, $pattern)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $pattern) {
            return $this->likeUnlocked($dbname, $field, $pattern);
        });
    }

    private function likeUnlocked($dbname, $field, $pattern)
    {
        if (!is_scalar($pattern)) {
            return false;
        }
        $result = [];
        $like = \noneDB\Internal\Query\Values::compileLike((string)$pattern);
        $found = $this->planner->eachMatch($dbname, [], function (array $records) use ($field, $like, &$result) {
            foreach ($records as $record) {
                $value = Values::fieldValue($record, $field);

                if (is_scalar($value) && !is_bool($value) && \noneDB\Internal\Query\Values::likeMatch($like, (string)$value)) {
                    $result[] = $record;
                }
            }
        }, true);
        return $found ? $result : false;
    }
}
}
namespace noneDB\Internal\Query {

use function abs, array_fill_keys, array_filter, array_key_exists, array_keys, array_map, array_slice, array_unique,
array_values, asort, atan2, cos, count, deg2rad, fmod, in_array, is_array, is_finite, is_float, is_int,
is_nan, max, min, round, sin, sort, sqrt, usort;

use const INF;




final class SpatialQueries
{

    private $k;

    private $rt;

    private $indexedCandidates;
    private $spatialIndexEnabled;
    private $cache;
    private $fieldIndex;
    private $geoJson;
    private $geometry;
    private $layout;
    private $locks;
    private $queryMethods;
    private $records;
    private $rtree;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->fieldIndex, $this->geoJson, $this->geometry, $this->layout, $this->locks, $this->queryMethods, $this->records, $this->rtree, $this->segments);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->indexedCandidates = &$k->indexedCandidates;
        $this->spatialIndexEnabled = &$k->spatialIndexEnabled;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->fieldIndex = null;
        $this->geoJson = null;
        $this->geometry = null;
        $this->layout = null;
        $this->locks = null;
        $this->queryMethods = null;
        $this->records = null;
        $this->rtree = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }












    private function spatialCandidates(string $dbname, string $field, array $boxes)
    {
        if (!$this->segments->dbExists($dbname)) {
            return;
        }
        $indexed = $this->spatialIndexEnabled && in_array($field, $this->fieldIndex->getIndexManifest($dbname)['spatial'], true);
        $sharded = $this->segments->isSharded($dbname);
        $global = ($indexed && $sharded) ? $this->rtree->readGlobalSpatialIndex($dbname, $field) : null;

        $done = false;
        try {
            foreach ($this->segments->listSegments($dbname) as $segment) {
                if ($done) {
                    $this->cache->evictBetweenSegments();
                    $done = false;
                }
                $keys = null;


                if ($indexed && $global !== null && $this->rtree->globalSpatialSkips($dbname, $field, $segment, $global, $boxes)) {
                    continue;
                }
                if ($indexed) {
                    try {
                        $keys = $this->rtree->rtreeSearchMBR($dbname, $field, $boxes, $segment);


                        $this->indexedCandidates = array_fill_keys($keys, true);
                    } catch (\Throwable $e) {
                        if ($e->getCode() === \noneDB::LOCK_FAILED) {
                            throw $e;
                        }
                        $keys = null;
                    }
                }
                if ($keys === null || !empty($keys)) {
                    foreach ($this->records->eachSegmentBatch($dbname, $segment, $keys) as $batch) {
                        yield from $batch;
                    }
                }
                $done = true;
            }
        } finally {
            $this->indexedCandidates = [];
        }
    }





    private function circleToBBoxes(float $lon, float $lat, float $radiusMeters): array
    {
        $latDeg = $radiusMeters / 111000.0;
        $minLat = $lat - $latDeg;
        $maxLat = $lat + $latDeg;
        if ($minLat <= -90 || $maxLat >= 90) {
            return [[-180.0, max(-90.0, $minLat), 180.0, min(90.0, $maxLat)]];
        }
        $cos = cos(deg2rad(max(abs($minLat), abs($maxLat))));
        $lonDeg = $cos > 1e-9 ? $radiusMeters / (111000.0 * $cos) : 360.0;
        if ($lonDeg >= 180) {
            return [[-180.0, $minLat, 180.0, $maxLat]];
        }
        $minLon = $lon - $lonDeg;
        $maxLon = $lon + $lonDeg;
        if ($minLon < -180) {
            return [[-180.0, $minLat, $maxLon, $maxLat], [$minLon + 360.0, $minLat, 180.0, $maxLat]];
        }
        if ($maxLon > 180) {
            return [[$minLon, $minLat, 180.0, $maxLat], [-180.0, $minLat, $maxLon - 360.0, $maxLat]];
        }
        return [[$minLon, $minLat, $maxLon, $maxLat]];
    }





    public function distanceToGeometry(float $lon, float $lat, array $geometry): float
    {
        $type = $geometry['type'] ?? '';
        $coords = $geometry['coordinates'] ?? [];
        switch ($type) {
            case 'Point':
                return $this->geometry->haversineDistance($lon, $lat, (float)$coords[0], (float)$coords[1]);
            case 'MultiPoint':
                $best = INF;
                foreach ($coords as $p) {
                    $best = min($best, $this->geometry->haversineDistance($lon, $lat, (float)$p[0], (float)$p[1]));
                }
                return $best;
            case 'LineString':
                return $this->distanceToPath($lon, $lat, $coords);
            case 'MultiLineString':
                $best = INF;
                foreach ($coords as $line) {
                    $best = min($best, $this->distanceToPath($lon, $lat, $line));
                }
                return $best;
            case 'Polygon':
                if ($this->geometry->pointInPolygon($lon, $lat, $coords)) {
                    return 0.0;
                }
                $best = INF;
                foreach ($coords as $ring) {
                    $best = min($best, $this->distanceToPath($lon, $lat, $ring));
                }
                return $best;
            case 'MultiPolygon':
                $best = INF;
                foreach ($coords as $polygon) {
                    $best = min($best, $this->distanceToGeometry($lon, $lat, ['type' => 'Polygon', 'coordinates' => $polygon]));
                }
                return $best;
            case 'GeometryCollection':
                $best = INF;
                foreach ($geometry['geometries'] ?? [] as $g) {
                    $best = min($best, $this->distanceToGeometry($lon, $lat, $g));
                }
                return $best;
        }
        return INF;
    }








    private function distanceToPath(float $lon, float $lat, array $points): float
    {
        $n = count($points);
        if ($n === 0) {
            return INF;
        }
        $cosLat = cos(deg2rad($lat));
        $xs = [];
        $ys = [];
        $best = INF;
        foreach ($points as $i => $point) {
            $xs[$i] = (float)$point[0];
            $ys[$i] = (float)$point[1];
            $best = min($best, $this->haversineA($lon, $lat, $cosLat, $xs[$i], $ys[$i]));
        }
        $points = array_keys($xs);
        $bounds = [];
        for ($e = 0; $e < $n - 1; $e++) {
            $i = $points[$e];
            $j = $points[$e + 1];
            $bound = $this->edgeBoxLowerBound($lon, $lat, $cosLat, $xs[$i], $ys[$i], $xs[$j], $ys[$j]);
            if ($bound < $best) {
                $bounds[$e] = $bound;
            }
        }
        asort($bounds);
        foreach ($bounds as $e => $bound) {
            if ($bound >= $best) {
                break;
            }
            $i = $points[$e];
            $j = $points[$e + 1];
            $best = min($best, $this->edgeMinimumA($lon, $lat, $cosLat, $xs[$i], $ys[$i], $xs[$j], $ys[$j]));
        }
        return 6371000.0 * (2 * atan2(sqrt($best), sqrt(1 - $best)));
    }




    private function haversineA(float $lon, float $lat, float $cosLat, float $x, float $y): float
    {
        $latDelta = deg2rad($y - $lat);
        $lonDelta = deg2rad($x - $lon);
        return sin($latDelta / 2) * sin($latDelta / 2) + $cosLat * cos(deg2rad($y)) * sin($lonDelta / 2) * sin($lonDelta / 2);
    }






    private function edgeBoxLowerBound(float $lon, float $lat, float $cosLat, float $ax, float $ay, float $bx, float $by): float
    {
        $loY = min($ay, $by);
        $hiY = max($ay, $by);
        $dLat = $lat < $loY ? $loY - $lat : ($lat > $hiY ? $lat - $hiY : 0.0);
        $loX = min($ax, $bx);
        $width = max($ax, $bx) - $loX;
        $dLon = 0.0;
        if ($width < 360) {
            $offset = fmod($lon - $loX, 360.0);
            if ($offset < 0) {
                $offset += 360.0;
            }
            if ($offset > $width) {
                $dLon = min($offset - $width, 360.0 - $offset);
            }
        }
        $cosMin = max(0.0, min(cos(deg2rad($loY)), cos(deg2rad($hiY))));
        $sLat = sin(deg2rad($dLat) / 2);
        $sLon = sin(deg2rad($dLon) / 2);
        return $sLat * $sLat + $cosLat * $cosMin * $sLon * $sLon;
    }





    private function edgeMinimumA(float $lon, float $lat, float $cosLat, float $ax, float $ay, float $bx, float $by): float
    {
        $dx = $bx - $ax;
        $dy = $by - $ay;
        $at = function (float $t) use ($lon, $lat, $cosLat, $ax, $ay, $dx, $dy) {
            return $this->haversineA($lon, $lat, $cosLat, $ax + $dx * $t, $ay + $dy * $t);
        };

        $px = fmod($ax - $lon + 540.0, 360.0) - 180.0;
        $qx = ($px + $dx) * $cosLat;
        $px *= $cosLat;
        $py = $ay - $lat;
        $qy = $by - $lat;
        $ex = $qx - $px;
        $ey = $qy - $py;
        $len2 = $ex * $ex + $ey * $ey;
        $best = $at($len2 > 0 ? max(0.0, min(1.0, -($px * $ex + $py * $ey) / $len2)) : 0.0);
        $ratio = 0.6180339887498949;
        $lo = 0.0;
        $hi = 1.0;
        $c = $hi - $ratio * ($hi - $lo);
        $d = $lo + $ratio * ($hi - $lo);
        $fc = $at($c);
        $fd = $at($d);
        for ($step = 0; $step < 60; $step++) {
            if ($fc < $fd) {
                $hi = $d;
                $d = $c;
                $fd = $fc;
                $c = $hi - $ratio * ($hi - $lo);
                $fc = $at($c);
            } else {
                $lo = $c;
                $c = $d;
                $fc = $fd;
                $d = $lo + $ratio * ($hi - $lo);
                $fd = $at($d);
            }
        }
        return min($best, $fc, $fd);
    }











    public function withinDistance(string $dbname, string $field, float $lon, float $lat, float $distanceMeters, array $options = []): array
    {
        \noneDB\Internal\Config\Configuration::checkNames($options, ['includeDistance'], 'option', ' of withinDistance()');
        if (array_key_exists('includeDistance', $options)) {
            \noneDB\Internal\Config\Configuration::optionBool('includeDistance', $options['includeDistance']);
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $lon, $lat, $distanceMeters, $options) {
            return $this->withinDistanceUnlocked($dbname, $field, $lon, $lat, $distanceMeters, $options);
        });
    }

    private function withinDistanceUnlocked(string $dbname, string $field, float $lon, float $lat, float $distanceMeters, array $options = []): array
    {
        $includeDistance = $options['includeDistance'] ?? false;
        if ($distanceMeters < 0 || is_nan($distanceMeters) || !is_finite($lon) || !is_finite($lat)) {
            return [];
        }
        $distanceMeters = min($distanceMeters, self::EARTH_HALF_CIRCUMFERENCE);
        $results = [];
        foreach ($this->spatialCandidates($dbname, $field, $this->circleToBBoxes($lon, $lat, $distanceMeters)) as $record) {
            $geometry = $record[$field] ?? null;
            if (!isset($this->indexedCandidates[$record['key']]) && (!is_array($geometry) || !$this->geoJson->validateGeoJSON($geometry)['valid'])) {
                continue;
            }
            $distance = $this->distanceToGeometry($lon, $lat, $geometry);
            if (is_finite($distance) && $distance <= $distanceMeters) {
                $record['_distance'] = round($distance, 2);
                $results[] = $record;
            }
        }
        usort($results, function ($a, $b) {
            return $a['_distance'] <=> $b['_distance'] ?: $a['key'] <=> $b['key'];
        });
        if (!$includeDistance) {
            foreach ($results as &$r) {
                unset($r['_distance']);
            }
            unset($r);
        }
        return $results;
    }






    public function withinBBox(string $dbname, string $field, float $minLon, float $minLat, float $maxLon, float $maxLat): array
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $minLon, $minLat, $maxLon, $maxLat) {
            return $this->withinBBoxUnlocked($dbname, $field, $minLon, $minLat, $maxLon, $maxLat);
        });
    }

    private function withinBBoxUnlocked(string $dbname, string $field, float $minLon, float $minLat, float $maxLon, float $maxLat): array
    {
        if (is_nan($minLon) || is_nan($minLat) || is_nan($maxLon) || is_nan($maxLat)) {
            return [];
        }

        $minLon = max(-180.0, min(180.0, $minLon));
        $maxLon = max(-180.0, min(180.0, $maxLon));
        $minLat = max(-90.0, min(90.0, $minLat));
        $maxLat = max(-90.0, min(90.0, $maxLat));
        if ($minLat > $maxLat) {
            [$minLat, $maxLat] = [$maxLat, $minLat];
        }
        $boxes = $minLon <= $maxLon
            ? [[$minLon, $minLat, $maxLon, $maxLat]]
            : [[$minLon, $minLat, 180.0, $maxLat], [-180.0, $minLat, $maxLon, $maxLat]];

        $results = [];
        foreach ($this->spatialCandidates($dbname, $field, $boxes) as $record) {
            $geometry = $record[$field] ?? null;
            if (!isset($this->indexedCandidates[$record['key']]) && (!is_array($geometry) || !$this->geoJson->validateGeoJSON($geometry)['valid'])) {
                continue;
            }
            $recordMBR = $this->geometry->calculateMBR($geometry);
            if ($recordMBR === null) {
                continue;
            }
            foreach ($boxes as $box) {
                if ($this->geometry->mbrOverlaps($recordMBR, $box)) {
                    $results[] = $record;
                    break;
                }
            }
        }
        return $results;
    }











    public function nearest(string $dbname, string $field, float $lon, float $lat, int $k, array $options = []): array
    {
        \noneDB\Internal\Config\Configuration::checkNames($options, ['maxDistance', 'includeDistance'], 'option', ' of nearest()');
        if (array_key_exists('maxDistance', $options) && $options['maxDistance'] !== null && !is_int($options['maxDistance']) && !is_float($options['maxDistance'])) {
            throw new \InvalidArgumentException("noneDB: 'maxDistance' must be a number of meters or null");
        }
        if (array_key_exists('includeDistance', $options)) {
            \noneDB\Internal\Config\Configuration::optionBool('includeDistance', $options['includeDistance']);
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $lon, $lat, $k, $options) {
            return $this->nearestUnlocked($dbname, $field, $lon, $lat, $k, $options);
        });
    }




    public function usesSpatialIndex(string $dbname, string $field): bool
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field) {
            return $this->spatialIndexEnabled && $this->segments->dbExists($dbname)
                && in_array($field, $this->fieldIndex->getIndexManifest($dbname)['spatial'], true);
        });
    }

    private function nearestUnlocked(string $dbname, string $field, float $lon, float $lat, int $k, array $options = []): array
    {
        $maxDistance = isset($options['maxDistance']) ? (float)$options['maxDistance'] : null;
        $includeDistance = $options['includeDistance'] ?? true;

        if ($k <= 0 || !is_finite($lon) || !is_finite($lat) || ($maxDistance !== null && is_nan($maxDistance)) || !$this->segments->dbExists($dbname)) {
            return [];
        }

        $indexed = $this->spatialIndexEnabled && in_array($field, $this->fieldIndex->getIndexManifest($dbname)['spatial'], true);

        $limit = min($maxDistance ?? self::EARTH_HALF_CIRCUMFERENCE, self::EARTH_HALF_CIRCUMFERENCE);
        $results = [];

        if ($indexed && $k < $this->queryMethods->countFast($dbname)) {



            $radius = 1000.0;
            while (true) {
                $radius = min($radius, $limit);
                $found = $this->withinDistanceUnlocked($dbname, $field, $lon, $lat, $radius, ['includeDistance' => true]);
                if ($radius >= $limit || (count($found) >= $k && $found[$k - 1]['_distance'] < round($radius, 2))) {
                    $results = $found;
                    break;
                }
                $radius *= 4;
            }
        } else {

            $order = function ($a, $b) {
                return $a['_distance'] <=> $b['_distance'] ?: $a['key'] <=> $b['key'];
            };
            $prune = max(4 * $k, 1024);
            foreach ($this->segments->listSegments($dbname) as $segment) {
                foreach ($this->records->eachSegmentBatch($dbname, $segment) as $batch) {
                    foreach ($batch as $record) {
                        $geometry = $record[$field] ?? null;
                        if (!is_array($geometry) || !$this->geoJson->validateGeoJSON($geometry)['valid']) {
                            continue;
                        }
                        $distance = $this->distanceToGeometry($lon, $lat, $geometry);
                        if (is_finite($distance) && ($maxDistance === null || $distance <= $maxDistance)) {
                            $record['_distance'] = round($distance, 2);
                            $results[] = $record;
                            if (count($results) > $prune) {
                                usort($results, $order);
                                $results = array_slice($results, 0, $k);
                            }
                        }
                    }
                }
                $this->cache->evictBetweenSegments();
            }
            usort($results, $order);
        }

        $results = array_slice($results, 0, $k);
        if (!$includeDistance) {
            foreach ($results as &$r) {
                unset($r['_distance']);
            }
            unset($r);
        }
        return $results;
    }








    public function withinPolygon(string $dbname, string $field, array $polygon): array
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $polygon) {
            return $this->withinPolygonUnlocked($dbname, $field, $polygon);
        });
    }

    private function withinPolygonUnlocked(string $dbname, string $field, array $polygon): array
    {
        $validation = $this->geoJson->validateGeoJSON($polygon);
        if (!$validation['valid'] || !in_array($validation['type'], ['Polygon', 'MultiPolygon'], true)) {
            return [];
        }
        $polygons = $validation['type'] === 'Polygon' ? [$polygon['coordinates']] : $polygon['coordinates'];
        $boxes = [];
        foreach ($polygons as $coords) {
            $boxes[] = $this->geometry->mbrFromPoints($coords[0]);
        }


        $parts = [];
        foreach ($polygons as $coords) {
            $holePoints = [];
            for ($h = 1; $h < count($coords); $h++) {
                $point = $this->pointInsideRing($coords[$h]);
                if ($point !== null) {
                    $holePoints[] = $point;
                }
            }
            $parts[] = ['coords' => $coords, 'holePoints' => $holePoints];
        }

        $results = [];
        foreach ($this->spatialCandidates($dbname, $field, $boxes) as $record) {
            $geometry = $record[$field] ?? null;
            if (!isset($this->indexedCandidates[$record['key']]) && (!is_array($geometry) || !$this->geoJson->validateGeoJSON($geometry)['valid'])) {
                continue;
            }
            if ($this->geometryWithinParts($geometry, $parts)) {
                $results[] = $record;
            }
        }
        return $results;
    }






    private function geometryWithinParts(array $geometry, array $parts): bool
    {
        $type = $geometry['type'] ?? '';
        $coords = $geometry['coordinates'] ?? [];
        $components = null;
        if ($type === 'MultiPoint') {
            $components = array_map(function ($p) {
                return ['type' => 'Point', 'coordinates' => $p];
            }, $coords);
        } elseif ($type === 'MultiLineString') {
            $components = array_map(function ($l) {
                return ['type' => 'LineString', 'coordinates' => $l];
            }, $coords);
        } elseif ($type === 'MultiPolygon') {
            $components = array_map(function ($p) {
                return ['type' => 'Polygon', 'coordinates' => $p];
            }, $coords);
        } elseif ($type === 'GeometryCollection') {

            $components = array_values(array_filter($geometry['geometries'] ?? [], function ($g) {
                return is_array($g) && $this->geometry->calculateMBR($g) !== null;
            }));
        }
        if ($components !== null) {
            if (empty($components)) {
                return false;
            }
            foreach ($components as $component) {
                if (!$this->geometryWithinParts($component, $parts)) {
                    return false;
                }
            }
            return true;
        }
        foreach ($parts as $part) {
            if ($this->geometryWithinPolygon($geometry, $part['coords'], $part['holePoints'])) {
                return true;
            }
        }
        return false;
    }





    private function pointInsideRing(array $ring): ?array
    {
        $ys = array_values(array_unique(array_map(function ($p) {
            return (float)$p[1];
        }, $ring)));
        sort($ys);
        if (count($ys) < 2) {
            return null;
        }
        $y = ($ys[0] + $ys[1]) / 2;
        $xs = [];
        $n = count($ring);
        for ($i = 0; $i < $n - 1; $i++) {
            [$x1, $y1] = [(float)$ring[$i][0], (float)$ring[$i][1]];
            [$x2, $y2] = [(float)$ring[$i + 1][0], (float)$ring[$i + 1][1]];
            if (($y1 <= $y && $y2 > $y) || ($y2 <= $y && $y1 > $y)) {
                $xs[] = $x1 + ($y - $y1) / ($y2 - $y1) * ($x2 - $x1);
            }
        }
        sort($xs);
        return count($xs) >= 2 ? [($xs[0] + $xs[1]) / 2, $y] : null;
    }








    private function geometryWithinPolygon(array $geometry, array $polygonCoords, array $holePoints): bool
    {
        $coords = $geometry['coordinates'] ?? [];
        switch ($geometry['type'] ?? '') {
            case 'Point':
                return $this->pointInPolygonClosed((float)$coords[0], (float)$coords[1], $polygonCoords);
            case 'LineString':
                return $this->pathWithinPolygon($coords, $polygonCoords);
            case 'Polygon':
                return $this->polygonWithinPolygon($coords, $polygonCoords, $holePoints);
        }
        return false;
    }





    private function polygonWithinPolygon(array $rings, array $polygonCoords, array $holePoints): bool
    {
        foreach ($rings as $ring) {
            if (!$this->pathWithinPolygon($ring, $polygonCoords)) {
                return false;
            }
        }
        foreach ($holePoints as [$x, $y]) {
            if ($this->geometry->pointInPolygon($x, $y, $rings)) {
                return false;
            }
        }
        return true;
    }




    private function pointInPolygonClosed(float $lon, float $lat, array $polygonCoords): bool
    {
        if (!$this->geoJson->pointOnRing($lon, $lat, $polygonCoords[0]) && !$this->geometry->pointInRing($lon, $lat, $polygonCoords[0])) {
            return false;
        }
        for ($i = 1; $i < count($polygonCoords); $i++) {
            if ($this->geometry->pointInRing($lon, $lat, $polygonCoords[$i]) && !$this->geoJson->pointOnRing($lon, $lat, $polygonCoords[$i])) {
                return false;
            }
        }
        return true;
    }






    private function pathWithinPolygon(array $points, array $polygonCoords): bool
    {
        foreach ($points as $point) {
            if (!$this->pointInPolygonClosed((float)$point[0], (float)$point[1], $polygonCoords)) {
                return false;
            }
        }
        $n = count($points);
        for ($i = 0; $i < $n - 1; $i++) {
            $a = [(float)$points[$i][0], (float)$points[$i][1]];
            $b = [(float)$points[$i + 1][0], (float)$points[$i + 1][1]];
            $ts = [0.0, 1.0];
            $alongX = abs($b[0] - $a[0]) >= abs($b[1] - $a[1]);
            foreach ($polygonCoords as $ring) {
                $m = count($ring);
                for ($j = 0; $j < $m - 1; $j++) {
                    if ($this->segmentsCrossProperly($a, $b, $ring[$j], $ring[$j + 1])) {
                        return false;
                    }
                    $v = [(float)$ring[$j][0], (float)$ring[$j][1]];
                    if ($this->geometry->crossProductDirection($a, $b, $v) == 0 && $this->geometry->onSegment($a, $b, $v) && $a != $b) {
                        $ts[] = $alongX ? ($v[0] - $a[0]) / ($b[0] - $a[0]) : ($v[1] - $a[1]) / ($b[1] - $a[1]);
                    }
                }
            }
            if (count($ts) > 2) {
                sort($ts);
                for ($k = 0; $k < count($ts) - 1; $k++) {
                    if ($ts[$k + 1] - $ts[$k] <= 0) {
                        continue;
                    }
                    $t = ($ts[$k] + $ts[$k + 1]) / 2;
                    if (!$this->pointInPolygonClosed($a[0] + $t * ($b[0] - $a[0]), $a[1] + $t * ($b[1] - $a[1]), $polygonCoords)) {
                        return false;
                    }
                }
            } elseif (!$this->pointInPolygonClosed(($a[0] + $b[0]) / 2, ($a[1] + $b[1]) / 2, $polygonCoords)) {
                return false;
            }
        }
        return true;
    }




    private function segmentsCrossProperly(array $p1, array $p2, array $p3, array $p4): bool
    {
        $d1 = $this->geometry->crossProductDirection($p3, $p4, $p1);
        $d2 = $this->geometry->crossProductDirection($p3, $p4, $p2);
        $d3 = $this->geometry->crossProductDirection($p1, $p2, $p3);
        $d4 = $this->geometry->crossProductDirection($p1, $p2, $p4);
        return (($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0));
    }

    public const EARTH_HALF_CIRCUMFERENCE = 20040000.0;
}
}
namespace noneDB\Internal\Query {

use noneDB\Internal\Core\WriteRejected;

use const NAN, PHP_INT_MIN;

use function array_flip, array_is_list, array_key_exists, array_key_last, array_keys, array_merge, array_pop, array_shift, array_slice, count,
implode, in_array, is_array, is_finite, is_float, is_int, is_string, preg_match, strlen, strncmp, strpos;







final class UpdateOps
{

    public const OPERATORS = ['set', 'unset', 'rename', 'inc', 'mul', 'min', 'max', 'push', 'addToSet', 'pull', 'pop', 'setOnInsert'];





    public static function check($ops, bool $upsert, &$set = null): ?string
    {
        $set = null;
        if (!is_array($ops) || $ops === []) {
            return 'Please check your update parameters';
        }

        $set = self::plainSet($ops);
        if ($set !== null) {
            return null;
        }
        $paths = [];
        foreach ($ops as $op => $fields) {
            if (!in_array($op, self::OPERATORS, true)) {
                return "unknown update operator '{$op}'";
            }
            if (!is_array($fields)) {
                return 'Please check your update parameters';
            }
            if ($op === 'setOnInsert' && !$upsert) {
                return 'setOnInsert needs upsert';
            }
            if ($op === 'unset') {
                if (!array_is_list($fields)) {
                    return 'Please check your update parameters';
                }
                foreach ($fields as $path) {
                    if (!is_string($path) && !is_int($path)) {
                        return 'Please check your update parameters';
                    }
                    $paths[] = (string)$path;
                }
                continue;
            }
            foreach ($fields as $path => $value) {
                $path = (string)$path;
                $paths[] = $path;
                switch ($op) {
                    case 'rename':
                        if (!is_string($value) && !is_int($value)) {
                            return 'Please check your update parameters';
                        }
                        $paths[] = (string)$value;
                        break;
                    case 'inc':
                    case 'mul':
                        if (!is_int($value) && !(is_float($value) && is_finite($value))) {
                            return "{$op} needs a finite number for '{$path}'";
                        }
                        break;
                    case 'pop':
                        if ($value !== 1 && $value !== -1) {
                            return "pop needs 1 or -1 for '{$path}'";
                        }
                        break;
                    case 'push':
                    case 'addToSet':
                    case 'pull':
                        if (self::listOperand($op, $value) === null) {
                            return "invalid {$op} value for '{$path}'";
                        }
                        break;
                }
            }
        }
        foreach ($paths as $i => $path) {
            if ($path === 'key' || strncmp($path, 'key.', 4) === 0) {
                return 'Please check your update parameters';
            }
            for ($j = $i + 1, $n = count($paths); $j < $n; $j++) {
                if (self::overlaps($path, $paths[$j])) {
                    return "update paths conflict: '{$path}' and '{$paths[$j]}'";
                }
            }
        }
        return null;
    }




    private static function overlaps(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (strlen($a) > strlen($b)) {
            [$a, $b] = [$b, $a];
        }
        return strncmp($b, $a . '.', strlen($a) + 1) === 0;
    }





    private static function listOperand(string $op, $value): ?array
    {
        $dollar = false;
        if (is_array($value)) {
            foreach (array_keys($value) as $k) {
                if (is_string($k) && $k !== '' && $k[0] === '$') {
                    $dollar = true;
                    break;
                }
            }
        }
        if (!$dollar) {
            return [[$value], null];
        }
        $allowed = $op === 'pull' ? ['$in'] : ($op === 'push' ? ['$each', '$slice'] : ['$each']);
        foreach (array_keys($value) as $k) {
            if (!in_array($k, $allowed, true)) {
                return null;
            }
        }
        $list = $value[$op === 'pull' ? '$in' : '$each'] ?? null;
        if (!is_array($list) || !array_is_list($list)) {
            return null;
        }
        $slice = $value['$slice'] ?? null;
        if ($slice !== null && !is_int($slice)) {
            return null;
        }
        return [$list, $slice];
    }





    public static function negated($amount)
    {
        if (is_int($amount)) {
            return $amount === PHP_INT_MIN ? NAN : -$amount;
        }
        return is_float($amount) ? -$amount : $amount;
    }





    public static function plainSet(array $ops): ?array
    {
        if (count($ops) !== 1 || !isset($ops['set']) || !is_array($ops['set'])) {
            return null;
        }
        foreach ($ops['set'] as $path => $value) {
            if ($path === 'key' || strpos((string)$path, '.') !== false) {
                return null;
            }
        }
        return $ops['set'];
    }






    public static function apply(array $record, array $ops, string $label): array
    {

        foreach (count($ops) === 1 ? $ops : array_flip(self::OPERATORS) as $op => $unused) {
            if (!isset($ops[$op]) || $op === 'setOnInsert') {
                continue;
            }
            if ($op === 'set') {
                foreach ($ops['set'] as $path => $operand) {
                    if (array_key_exists($path, $record) || strpos((string)$path, '.') === false) {
                        $record[$path] = $operand;
                    } else {
                        $record = self::write($record, (string)$path, $operand, $label);
                    }
                }
                continue;
            }
            if ($op === 'unset') {
                foreach ($ops[$op] as $path) {
                    $record = self::remove($record, (string)$path);
                }
                continue;
            }
            foreach ($ops[$op] as $path => $operand) {
                $path = (string)$path;
                $current = Values::fieldValue($record, $path, $found);
                switch ($op) {
                    case 'rename':
                        if ($found) {
                            $record = self::write(self::remove($record, $path), (string)$operand, $current, $label);
                        }
                        break;
                    case 'inc':
                    case 'mul':
                        $record = self::write($record, $path, self::arithmetic($op, $found, $current, $operand, $path, $label), $label);
                        break;
                    case 'min':
                    case 'max':
                        $c = $found ? Values::compareSortValues($operand, $current) : 0;
                        if (!$found || ($op === 'min' ? $c < 0 : $c > 0)) {
                            $record = self::write($record, $path, $operand, $label);
                        }
                        break;
                    case 'push':
                    case 'addToSet':
                        [$values, $slice] = self::listOperand($op, $operand);
                        $list = $found ? self::listOf($op, $current, $path, $label) : [];
                        if ($op === 'push') {
                            $list = array_merge($list, $values);
                        } else {
                            foreach ($values as $value) {
                                if (!in_array($value, $list, true)) {
                                    $list[] = $value;
                                }
                            }
                        }
                        if ($slice !== null) {
                            $list = $slice >= 0 ? array_slice($list, 0, $slice) : array_slice($list, $slice);
                        }
                        $record = self::write($record, $path, $list, $label);
                        break;
                    case 'pull':
                        if ($found) {
                            [$values] = self::listOperand($op, $operand);
                            $kept = [];
                            foreach (self::listOf($op, $current, $path, $label) as $value) {
                                if (!in_array($value, $values, true)) {
                                    $kept[] = $value;
                                }
                            }
                            $record = self::write($record, $path, $kept, $label);
                        }
                        break;
                    case 'pop':
                        if ($found) {
                            $list = self::listOf($op, $current, $path, $label);
                            if ($list !== []) {
                                $operand === 1 ? array_pop($list) : array_shift($list);
                                $record = self::write($record, $path, $list, $label);
                            }
                        }
                        break;
                }
            }
        }
        if (array_key_exists('key', $record) && array_key_last($record) !== 'key') {
            $key = $record['key'];
            unset($record['key']);
            $record['key'] = $key;
        }
        return $record;
    }





    private static function arithmetic(string $op, bool $found, $current, $amount, string $path, string $label)
    {
        if (!$found) {
            return $op === 'inc' ? $amount : (is_int($amount) ? 0 : 0.0);
        }
        if (!is_int($current) && !is_float($current)) {
            throw new WriteRejected("{$op}: '{$path}' of {$label} is not a number");
        }
        $result = $op === 'inc' ? $current + $amount : $current * $amount;
        if (is_int($current) && is_int($amount) && !is_int($result)) {
            throw new WriteRejected("{$op}: '{$path}' of {$label} overflows");
        }
        if (is_float($result) && !is_finite($result)) {
            throw new WriteRejected("{$op}: '{$path}' of {$label} is not finite");
        }
        return $result;
    }





    private static function listOf(string $op, $value, string $path, string $label): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new WriteRejected("{$op}: '{$path}' of {$label} is not a list");
        }
        return $value;
    }






    public static function write(array $record, string $path, $value, string $label): array
    {
        $segments = array_key_exists($path, $record) ? null : Values::pathSegments($path);
        if ($segments === null) {
            $record[$path] = $value;
            return $record;
        }
        return self::writeAt($record, $segments, 0, $value, $path, $label);
    }

    private static function writeAt(array $node, array $segments, int $i, $value, string $path, string $label): array
    {
        $segment = $segments[$i];
        if ($node !== [] && array_is_list($node)) {
            if (preg_match('/\A(0|[1-9][0-9]*)\z/', $segment) !== 1 || (int)$segment > count($node)) {
                throw new WriteRejected("cannot set '{$path}' of {$label}: '" . implode('.', array_slice($segments, 0, $i)) . "' is a list");
            }
            $segment = (int)$segment;
        }
        if ($i === count($segments) - 1) {
            $node[$segment] = $value;
            return $node;
        }
        $child = array_key_exists($segment, $node) ? $node[$segment] : [];
        if (!is_array($child)) {
            throw new WriteRejected("cannot set '{$path}' of {$label}: '" . implode('.', array_slice($segments, 0, $i + 1)) . "' is not an object");
        }
        $node[$segment] = self::writeAt($child, $segments, $i + 1, $value, $path, $label);
        return $node;
    }





    public static function remove(array $record, string $path): array
    {
        $segments = array_key_exists($path, $record) ? null : Values::pathSegments($path);
        if ($segments === null) {
            unset($record[$path]);
            return $record;
        }
        return self::removeAt($record, $segments, 0);
    }

    private static function removeAt(array $node, array $segments, int $i): array
    {
        $segment = $segments[$i];
        if (!array_key_exists($segment, $node)) {
            return $node;
        }
        if ($i === count($segments) - 1) {
            if (array_is_list($node)) {
                $node[$segment] = null;
            } else {
                unset($node[$segment]);
            }
            return $node;
        }
        if (is_array($node[$segment])) {
            $node[$segment] = self::removeAt($node[$segment], $segments, $i + 1);
        }
        return $node;
    }







    public static function upsertRecord(array $filters, array $ops): array
    {
        $record = [];
        foreach ($filters as $filter) {
            $record = self::equalities($record, $filter);
        }
        foreach ($ops['setOnInsert'] ?? [] as $path => $value) {
            $record = self::write($record, (string)$path, $value, 'the new record');
        }
        $record = self::apply($record, $ops, 'the new record');
        if ($record === []) {
            throw new WriteRejected('upsert would insert an empty record');
        }
        return $record;
    }

    private static function equalities(array $record, array $filter): array
    {
        foreach ($filter as $field => $value) {
            $field = (string)$field;
            if ($field === '$and') {
                foreach ($value as $sub) {
                    $record = self::equalities($record, $sub);
                }
            } elseif ($field === '$or' || $field === '$nor') {
                continue;
            } elseif (Matcher::isOperatorSpec($value)) {
                if (array_key_exists('$eq', $value)) {
                    $record = self::write($record, $field, $value['$eq'], 'the new record');
                }
            } else {
                $record = self::write($record, $field, $value, 'the new record');
            }
        }
        return $record;
    }




    public static function filterNamesKey(array $filter): bool
    {
        foreach ($filter as $field => $value) {
            if ((string)$field === 'key') {
                return true;
            }
            if ((string)$field === '$and' && is_array($value)) {
                foreach ($value as $sub) {
                    if (is_array($sub) && self::filterNamesKey($sub)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}
}
namespace noneDB\Internal\Query {

use function array_key_exists, end, reset;




final class Utility
{

    private $k;

    private $rt;

    private $fieldIndexEnabled;
    private $cache;
    private $fieldIndex;
    private $findFilter;
    private $layout;
    private $locks;
    private $planner;
    private $records;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->fieldIndex, $this->findFilter, $this->layout, $this->locks, $this->planner, $this->records, $this->segments);
    }





    public function bind(): void
    {
        $this->fieldIndexEnabled = &$this->k->fieldIndexEnabled;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->fieldIndex = null;
        $this->findFilter = null;
        $this->layout = null;
        $this->locks = null;
        $this->planner = null;
        $this->records = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }











    public function first($dbname, $filter = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $filter) {
            return $this->firstUnlocked($dbname, $filter);
        });
    }

    private function firstUnlocked($dbname, $filter = 0)
    {
        $first = null;
        $this->planner->eachMatch($dbname, $filter, function (array $records) use (&$first) {
            $first = reset($records);
            return false;
        });
        return $first;
    }







    public function last($dbname, $filter = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $filter) {
            return $this->lastUnlocked($dbname, $filter);
        });
    }

    private function lastUnlocked($dbname, $filter = 0)
    {
        $last = null;
        $this->planner->eachMatch($dbname, $filter, function (array $records) use (&$last) {
            $last = end($records);
        }, true);
        return $last;
    }







    public function exists($dbname, $filter)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $filter) {
            return $this->existsUnlocked($dbname, $filter);
        });
    }

    private function existsUnlocked($dbname, $filter)
    {
        $found = false;
        $this->planner->eachMatch($dbname, $filter, function () use (&$found) {
            $found = true;
            return false;
        });
        return $found;
    }










    public function between($dbname, $field, $min, $max, $filter = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $min, $max, $filter) {
            return $this->betweenUnlocked($dbname, $field, $min, $max, $filter);
        });
    }

    private function betweenUnlocked($dbname, $field, $min, $max, $filter = 0)
    {


        $result = [];
        $collect = function (array $records) use ($field, $min, $max, &$result) {
            foreach ($records as $record) {
                if (array_key_exists($field, $record)) {
                    $value = $record[$field];
                } else {
                    $value = Values::fieldValue($record, $field, $has);
                    if (!$has) {
                        continue;
                    }
                }
                $lo = Values::compareValues($value, $min);
                $hi = Values::compareValues($value, $max);
                if ($lo !== null && $hi !== null && $lo >= 0 && $hi <= 0) {
                    $result[] = $record;
                }
            }
        };

        if (!$this->eachRangeCandidate($dbname, $field, ['$gte' => $min, '$lte' => $max], $filter, $collect)
            && !$this->planner->eachMatch($dbname, $filter, $collect, true)) {
            return false;
        }
        return $result;
    }








    private function eachRangeCandidate($dbname, $field, array $conditions, $filter, callable $visit)
    {
        $filters = $this->findFilter->normalizeFilter($filter);
        if ($filters === null || FindFilter::hasKeyList($filters) || !$this->segments->dbExists($dbname) || !$this->fieldIndexEnabled
            || !$this->fieldIndex->isFieldIndexed($dbname, $field)) {
            return false;
        }
        $compiled = $filters === [] ? null : Matcher::compileFacade($filters);
        $done = false;
        foreach ($this->segments->listSegments($dbname) as $segment) {
            if ($done) {
                $this->cache->evictBetweenSegments();
            }
            $done = true;
            $keys = $this->fieldIndex->fieldIndexRangeCandidates($dbname, $segment, $field, $conditions);
            if ($keys === null || !empty($keys)) {
                foreach ($this->records->eachSegmentBatch($dbname, $segment, $keys) as $batch) {
                    if ($compiled !== null) {
                        $matches = [];
                        foreach ($batch as $key => $record) {
                            if (Matcher::matches($record, $compiled)) {
                                $matches[$key] = $record;
                            }
                        }
                        $batch = $matches;
                    }
                    if (!empty($batch)) {
                        $visit($batch);
                    }
                }
            }
        }
        return true;
    }
}
}
namespace noneDB\Internal\Query {

use function array_is_list, array_key_exists, bin2hex, count, explode, function_exists, is_array, is_bool, is_float, is_int, is_nan,
is_numeric, is_object, is_string, json_encode, mb_convert_case, pack, preg_last_error, preg_last_error_msg,
preg_match, preg_quote, spl_object_id, str_replace, strcmp, strlen, strncmp, strpos, substr;

use const MB_CASE_FOLD, PREG_BAD_UTF8_ERROR, PREG_BAD_UTF8_OFFSET_ERROR, PREG_NO_ERROR;




final class Values
{

    public const TYPES = ['string', 'int', 'float', 'number', 'bool', 'null', 'array', 'object'];





    public function bind(): void
    {
    }




    public function unbind(): void
    {
    }







    public static function pathSegments($field)
    {
        $field = (string)$field;
        if (strpos($field, '.') === false) {
            return null;
        }
        $segments = explode('.', $field);
        foreach ($segments as $segment) {
            if ($segment === '') {
                return null;
            }
        }
        return $segments;
    }








    public static function fieldValue(array $record, $field, &$found = null)
    {
        if (array_key_exists($field, $record)) {
            $found = true;
            return $record[$field];
        }
        $segments = self::pathSegments($field);
        if ($segments === null) {
            $found = false;
            return null;
        }
        $value = $record;
        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                $found = false;
                return null;
            }
            $value = $value[$segment];
        }
        $found = true;
        return $value;
    }




    public static function hasType($value, array $types): bool
    {
        foreach ($types as $type) {
            switch ($type) {
                case 'string': $ok = is_string($value);
                    break;
                case 'int': $ok = is_int($value);
                    break;
                case 'float': $ok = is_float($value);
                    break;
                case 'number': $ok = is_int($value) || is_float($value);
                    break;
                case 'bool': $ok = is_bool($value);
                    break;
                case 'null': $ok = $value === null;
                    break;
                case 'array': $ok = is_array($value) && array_is_list($value);
                    break;
                default: $ok = is_array($value) && ($value === [] || !array_is_list($value));
            }
            if ($ok) {
                return true;
            }
        }
        return false;
    }





    public function valueKeyFunction()
    {
        return \Closure::fromCallable([self::class, 'valueKey']);
    }






    public static function collectUnique(array $records, $field, array &$seen, array &$values)
    {
        foreach ($records as $record) {
            $value = self::fieldValue($record, $field);
            if ($value !== null) {
                $id = self::valueKey($value);
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $values[] = $value;
                }
            }
        }
    }






    public static function valueKey($v)
    {
        if ($v === null) {
            return 'n';
        }
        if ($v === true) {
            return 't';
        }
        if ($v === false) {
            return 'f';
        }
        if (is_int($v)) {
            return 'i' . $v;
        }
        if (is_float($v)) {


            return 'd' . bin2hex(pack('E', $v == 0 ? 0.0 : $v));
        }
        if (is_string($v)) {
            return 's' . $v;
        }
        if (is_array($v)) {
            $key = 'a' . count($v) . ':';
            foreach ($v as $k => $item) {
                $kk = (is_int($k) ? 'i' : 's') . $k;
                $id = self::valueKey($item);
                $key .= strlen($kk) . ':' . $kk . strlen($id) . ':' . $id;
            }
            return $key;
        }
        return is_object($v) ? 'o' . spl_object_id($v) : 'r' . (int)$v;
    }






    public static function compareSortValues($a, $b)
    {
        return self::sortKey($a) <=> self::sortKey($b);
    }







    public static function sortKey($v)
    {
        if ($v === null) {
            return [0, 0];
        }
        if (is_bool($v)) {
            return [1, $v];
        }
        if (is_int($v) || is_float($v)) {
            return [2, $v];
        }
        if (is_string($v)) {


            return is_numeric($v) ? [3, $v + 0] : [4, $v];
        }
        return [5, (string)json_encode($v)];
    }





    public function sortKeyFunction()
    {
        return \Closure::fromCallable([self::class, 'sortKey']);
    }




    public static function hasMbstring(): bool
    {
        return function_exists('mb_convert_case');
    }






    public static function compareValues($a, $b): ?int
    {
        if ($a === null || $b === null || is_bool($a) || is_bool($b) || is_array($a) || is_array($b) || is_object($a) || is_object($b)) {
            return null;
        }

        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return null;
        }
        $numA = self::numberOf($a);
        $numB = self::numberOf($b);
        if ($numA !== null && $numB !== null) {
            return $numA <=> $numB;
        }
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) <=> 0;
        }
        return null;
    }





    public static function numberOf($value)
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_string($value)) {
            return is_numeric($value) ? $value + 0 : null;
        }
        return null;
    }



    public static function regexMatch(string $regex, string $subject): bool
    {
        $result = @preg_match($regex, $subject);
        if ($result === false) {
            $error = preg_last_error();
            if ($error === PREG_BAD_UTF8_ERROR || $error === PREG_BAD_UTF8_OFFSET_ERROR) {
                return false;
            }
            if ($error === PREG_NO_ERROR) {
                throw new \InvalidArgumentException('noneDB: invalid regular expression');
            }
            throw new \RuntimeException('noneDB: regular expression failed (' . preg_last_error_msg() . ')');
        }
        return $result === 1;
    }





    public static function foldCase(string $s): string
    {
        return str_replace("\u{0307}", '', mb_convert_case($s, MB_CASE_FOLD, 'UTF-8'));
    }





    public static function compileLike(string $pattern): array
    {
        $start = $pattern !== '' && $pattern[0] === '^';
        $end = strlen($pattern) > ($start ? 1 : 0) && substr($pattern, -1) === '$';
        $body = (string)substr($pattern, $start ? 1 : 0, strlen($pattern) - ($start ? 1 : 0) - ($end ? 1 : 0));
        $utf8 = preg_match('//u', $body) === 1;
        return [
            'start' => $start, 'end' => $end,

            'folded' => $utf8 && self::hasMbstring() ? self::foldCase($body) : null,


            'regex' => '~' . ($start ? '^' : '') . preg_quote($body, '~') . ($end ? '$' : '') . '~D' . ($utf8 ? 'iu' : 'i'),
        ];
    }



    public static function likeMatch(array $like, string $subject): bool
    {
        if ($like['folded'] === null || preg_match('//u', $subject) !== 1) {
            return self::regexMatch($like['regex'], $subject);
        }
        $t = self::foldCase($subject);
        $b = $like['folded'];
        if ($like['start'] && $like['end']) {
            return $t === $b;
        }
        if ($like['start']) {
            return strncmp($t, $b, strlen($b)) === 0;
        }
        if ($like['end']) {
            return $b === '' || (strlen($t) >= strlen($b) && substr($t, -strlen($b)) === $b);
        }
        return $b === '' || strpos($t, $b) !== false;
    }
}
}
namespace noneDB\Internal\Recovery {

use function array_filter, array_keys, array_map, array_merge, array_values, basename, bin2hex, clearstatcache, fclose,
fflush, file_exists, filesize, fopen, fread, fseek, fwrite, hash_file, hash_final, hash_init, hash_update,
in_array, is_dir, is_file, is_int, min, random_bytes, rename, rtrim, strlen, strpos, substr, unlink;




final class Recovery
{

    private $k;

    private $rt;

    private $durable;
    private $lockRegistry;
    private $noWrites;
    private $cache;
    private $checkpoints;
    private $io;
    private $layout;
    private $locks;
    private $recoveryLog;
    private $secondary;
    private $segments;
    private $shardMeta;
    private $sync;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->io, $this->layout, $this->locks, $this->recoveryLog, $this->secondary, $this->segments, $this->shardMeta, $this->sync);
    }





    public function bind(): void
    {
        $rt = $this->rt;
        $this->durable = &$this->k->durable;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->noWrites = &$rt->noWrites;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->checkpoints = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->recoveryLog = null;
        $this->secondary = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->sync = null;
        $this->k = null;
        $this->rt = null;
    }








    public function recoverPendingIndexes($dbname, $path)
    {
        $pending = $this->lockRegistry[$path]['flags']['j'] ?? [];
        $known = $this->segments->listSegments($dbname);
        $segments = isset($pending['*']) ? $known : array_map(function ($segment) {
            return $segment === 'main' ? null : (int)substr($segment, 1);
        }, array_keys($pending));
        $segments = array_values(array_filter($segments, function ($shardId) use ($known) {
            return in_array($shardId, $known, true);
        }));
        $covered = [];
        foreach ($segments as $shardId) {
            $index = $this->checkpoints->readJsonlIndex($dbname, $shardId);
            $covered[\noneDB\Internal\Storage\Layout::segmentName($shardId)] = $index === null ? 0 : (int)$index['s'];
            $this->cache->evictBetweenSegments();
        }
        $this->removeStaleTemps($dbname);
        if (isset($pending['*'])) {
            $this->removeUnprovenFiles($dbname, $this->layout->genDir($dbname), $covered);
        }
        if ($this->segments->isSharded($dbname)) {

            $this->shardMeta->recountMeta($dbname);
        }
        unset($this->lockRegistry[$path]['flags']['j']);
        $this->locks->saveLockState($path);
    }











    private function removeUnprovenFiles($dbname, $gen, array $covered)
    {
        $unproven = array_merge(
            $this->segments->listFilesWithPrefix($gen . 'indexes/', '/\.gfx$/'),
            $this->segments->listFilesWithPrefix($gen . 'spatial/', '/\.grx$/')
        );
        foreach ([$gen . 'segments/' => '/\.kix$/', $gen . 'indexes/' => '/\.fx$/', $gen . 'spatial/' => '/\.rx$/'] as $dir => $kind) {
            foreach ($this->segments->listFilesWithPrefix($dir, $kind) as $file) {
                $name = basename($file);
                $header = $kind === '/\.kix$/' ? \noneDB\Internal\Storage\KeyIndex::readHeader($file) : $this->secondary->readSecondaryHeader($file);
                if (is_int($header['s'] ?? null) && $header['s'] > ($covered[substr($name, 0, (int)strpos($name, '.'))] ?? 0)) {
                    $unproven[] = $file;
                }
            }
        }
        foreach ($unproven as $file) {
            clearstatcache(true, $file);
            if (!$this->io->fsUnlink($file) && file_exists($file)) {
                throw new \RuntimeException("noneDB: database '{$dbname}' could not be recovered: its file " . basename($file) . " can't be removed");
            }
        }
    }







    public function quarantineAndCut($dbname, $shardId, $path, $from, $to, $action = 'cut-tail')
    {
        $quarantine = $this->quarantineBytes($dbname, $shardId, $path, $from, $to);
        if (!$this->io->fsTruncate($path, $from)) {
            throw new \RuntimeException("noneDB: could not cut the torn end of a file of database '{$dbname}'");
        }
        $this->recoveryLog->logRecoveryEvent($dbname, ['action' => $action, 'id' => $quarantine['id'], 'file' => basename($path),
            'quarantine' => $quarantine['file'], 'bytesVerified' => true, 'powerLossDurable' => $quarantine['durable']], $quarantine['id']);
        return $quarantine;
    }








    public function quarantineBytes($dbname, $shardId, $path, $from, $to)
    {
        $length = $to - $from;
        $seg = $shardId === 'b' ? 'buffer' : \noneDB\Internal\Storage\Layout::segmentName($shardId);
        $src = @fopen($path, 'rb');
        if ($src === false) {
            throw new \RuntimeException("noneDB: could not read bytes to quarantine in database '{$dbname}'");
        }
        $dir = $this->layout->dbHome($dbname) . 'recovery/';
        if (!is_dir($dir)) {
            $this->io->fsMkdir($dir);
        }
        $tmp = $dir . 'q.tmp' . bin2hex(random_bytes(4));
        $this->locks->noteWrite($tmp);
        $out = null;
        try {
            $out = @fopen($tmp, 'xb');
            if ($out === false) {
                throw new \RuntimeException("noneDB: could not create a quarantine file for database '{$dbname}'");
            }
            $this->io->setPermissions($tmp);
            $hash = hash_init('sha256');
            fseek($src, $from);
            $left = $length;
            while ($left > 0) {
                $chunk = (string)fread($src, min(65536, $left));
                if ($chunk === '') {
                    throw new \RuntimeException("noneDB: could not read bytes to quarantine in database '{$dbname}'");
                }
                hash_update($hash, $chunk);
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException("noneDB: could not write a quarantine file for database '{$dbname}'");
                }
                $left -= strlen($chunk);
            }
            $sha = hash_final($hash);

            $fileSynced = fflush($out) ? $this->sync->syncHandle($out, $tmp) : false;
            fclose($out);
            $out = null;
            if ($this->durable) {
                $this->sync->noteRequired('file', $fileSynced === true);
                if ($fileSynced !== true) {
                    throw $this->sync->failure('file', $tmp, false);
                }
            }

            $id = "{$seg}.{$from}.{$length}.{$sha}";
            $name = "q.{$id}.bin";
            $target = $dir . $name;
            clearstatcache(true, $target);
            if (file_exists($target)) {
                @unlink($tmp);
                $fileSynced = null;
            } elseif (!@rename($tmp, $target)) {
                throw new \RuntimeException("noneDB: could not publish a quarantine file for database '{$dbname}'");
            }
            $dirSynced = $this->sync->syncDirectory(rtrim($dir, '/'));
            if ($this->durable) {

                $this->sync->noteRequired('dir', $dirSynced === true);
                if ($dirSynced !== true) {
                    throw $this->sync->failure('dir', $dir, false);
                }
            }
            if (@filesize($target) !== $length || hash_file('sha256', $target) !== $sha) {
                throw new \RuntimeException("noneDB: quarantine file {$name} doesn't match the bytes it should hold");
            }
            if ($fileSynced === false || $dirSynced === false) {
                $durable = false;
            } elseif ($dirSynced === null) {
                $durable = 'unknown';
            } else {
                $durable = true;
            }
            return ['id' => $id, 'file' => $name, 'durable' => $durable];
        } finally {
            fclose($src);
            if ($out !== null && $out !== false) {
                fclose($out);
            }
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }






    public function removeStaleTemps($dbname)
    {
        $home = $this->layout->dbHome($dbname);
        $gen = $this->layout->genDir($dbname);
        foreach ([$home, $home . 'recovery/', $gen, $gen . 'segments/', $gen . 'indexes/', $gen . 'spatial/', $gen . 'buffer/'] as $dir) {
            $this->removeStaleTemp($dir);
        }
    }





    public function removeStaleTemp($prefix)
    {
        if ($this->noWrites > 0) {
            return;
        }
        foreach ($this->segments->listFilesWithPrefix($prefix, '/\.tmp[0-9a-f]{8}$/') as $file) {
            @unlink($file);
        }
    }
}
}
namespace noneDB\Internal\Recovery {

use function array_merge, array_slice, clearstatcache, dirname, fclose, fgets, file_get_contents, filesize,
fopen, is_array, is_dir, json_decode, json_encode, max, strpos, substr, time;

use const LOCK_EX;




final class RecoveryLog
{

    private $k;

    private $rt;

    private $lockRegistry;
    private $metrics;
    private $noWrites;
    private $pendingRecoveryEvents;
    private $io;
    private $layout;
    private $locks;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->io, $this->layout, $this->locks);
    }





    public function bind(): void
    {
        $rt = $this->rt;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->metrics = &$rt->metrics;
        $this->noWrites = &$rt->noWrites;
        $this->pendingRecoveryEvents = &$rt->pendingRecoveryEvents;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->k = null;
        $this->rt = null;
    }


    private function getRecoveryLogPath($dbname)
    {
        return $this->layout->dbHome($dbname) . 'recovery/log.jsonl';
    }





    public function logRecoveryEvent($dbname, array $event, $dedupId = null)
    {
        try {
            $path = $this->getRecoveryLogPath($dbname);
            if ($dedupId !== null) {
                $id = '"id":' . json_encode($dedupId);
                foreach ([substr($path, 0, -6) . '.1.jsonl', $path] as $file) {
                    $content = @file_get_contents($file);

                    if ($content !== false && (strpos($content, $id . ',') !== false || strpos($content, $id . '}') !== false)) {
                        return;
                    }
                }
            }
            clearstatcache(true, $path);
            if (!is_dir(dirname($path))) {
                $this->io->fsMkdir(dirname($path));
            }
            if (@filesize($path) > 1048576) {
                $this->io->fsRename($path, substr($path, 0, -6) . '.1.jsonl');
            }
            $line = $this->io->encodeJson(['t' => time()] + $event);
            if ($line !== false && $this->io->appendToFile($path, $line . "\n") !== false) {
                $this->metrics['recoveryEvents']++;
                $this->metrics['recoveryActions'][$event['action']] = ($this->metrics['recoveryActions'][$event['action']] ?? 0) + 1;
            }
        } catch (\Throwable $ignored) {
        }
    }





    public function reportRecoveryEvent($dbname, array $event)
    {
        $lock = $this->locks->getLockPath($dbname);
        if ($this->noWrites === 0 && isset($this->lockRegistry[$lock]) && $this->lockRegistry[$lock]['mode'] === LOCK_EX) {
            $this->logRecoveryEvent($dbname, $event, $event['id']);
        } else {
            $this->pendingRecoveryEvents[$lock][$event['id']] = ['t' => time()] + $event;
        }
    }

    public function getRecoveryLogEntries($dbname)
    {
        $path = $this->getRecoveryLogPath($dbname);
        $entries = [];
        foreach ([substr($path, 0, -6) . '.1.jsonl', $path] as $file) {
            $fp = @fopen($file, 'rb');
            if ($fp === false) {
                continue;
            }
            while (($line = fgets($fp)) !== false) {
                $entry = substr($line, -1) === "\n" ? json_decode($line, true) : null;
                if (is_array($entry)) {
                    $entries[] = $entry;
                }
            }
            fclose($fp);
        }
        return $entries;
    }

    public function getRecoveryLog($dbname, $limit = 100)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        $read = function () use ($dbname, $limit) {

            $pending = [];
            foreach ($this->pendingRecoveryEvents[$this->locks->getLockPath($dbname)] ?? [] as $event) {
                $pending[] = $event + ['persisted' => false];
            }
            $limit = max(0, (int)$limit);
            return $limit === 0 ? [] : array_slice(array_merge($this->getRecoveryLogEntries($dbname), $pending), -$limit);
        };
        return $this->locks->withLock($dbname, false, $read);
    }
}
}
namespace noneDB\Internal\Recovery {

use function array_keys, basename, clearstatcache, dirname, fclose, file_exists, fopen, fread, fseek, fstat, ftruncate, strlen, strncmp, strpos, substr;




final class RollbackScope
{

    private $k;

    private $rt;

    private $durable;
    private $lockRegistry;
    private $noWrites;
    private $txn;
    private $pendingRecoveryEvents;
    private $cache;
    private $checkpoints;
    private $io;
    private $locks;
    private $recovery;
    private $recoveryLog;
    private $segments;
    private $shardMeta;
    private $sync;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->io, $this->locks, $this->recovery, $this->recoveryLog, $this->segments, $this->shardMeta, $this->sync, $this->txnJournal);
    }





    public function bind(): void
    {
        $rt = $this->rt;
        $this->durable = &$this->k->durable;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->noWrites = &$rt->noWrites;
        $this->txn = &$rt->txn;
        $this->pendingRecoveryEvents = &$rt->pendingRecoveryEvents;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->checkpoints = null;
        $this->io = null;
        $this->locks = null;
        $this->recovery = null;
        $this->recoveryLog = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->sync = null;
        $this->txnJournal = null;
        $this->k = null;
        $this->rt = null;
    }









    public function runWriteScope($dbname, $path, callable $fn, $op = 'write')
    {
        if ($op !== null) {
            if (!empty($this->pendingRecoveryEvents[$path]) && $this->noWrites === 0) {

                $events = $this->pendingRecoveryEvents[$path];
                unset($this->pendingRecoveryEvents[$path]);
                foreach ($events as $id => $event) {
                    $this->recoveryLog->logRecoveryEvent($dbname, $event, $id);
                }
            }
            $this->lockRegistry[$path]['wrote'] = false;
            if ($this->durable) {
                $this->lockRegistry[$path]['syncs'] = [];
            }
        }
        $this->lockRegistry[$path]['scope'] = ['marks' => [], 'deferred' => [], 'after' => [], 'independent' => false, 'derived' => [], 'counters' => null];
        if ($op === 'bulkWrite' || $op === 'transaction') {



            $this->lockRegistry[$path]['scope']['journal'] = $op === 'bulkWrite' ? true : $this->txn['id'];
        }
        try {
            $result = $fn();
            if (isset($this->lockRegistry[$path]['scope']['journal']['id'])) {
                if ($this->txn === null || $this->txn['state'] === 'open') {
                    $this->txnJournal->commit($dbname, $path);
                    if ($this->txn !== null) {
                        $this->txn['state'] = 'committed';
                    }
                } elseif ($this->txnJournal->finish($dbname, $path)) {
                    $this->txn['ended'][$path] = true;
                } else {



                    $this->lockRegistry[$path]['scope']['deferred'] = [];
                    $this->lockRegistry[$path]['scope']['after'] = [];
                    $this->lockRegistry[$path]['rolledBack'] = true;
                }
            }
        } catch (\Throwable $e) {
            try {
                $this->rollbackScope($dbname, $path, $e);
            } catch (\Throwable $thrown) {
                if ($op !== null) {
                    $this->finishOperation($dbname, $path, $op, $thrown);
                }
                throw $thrown;
            }
        }

        $deferred = $this->lockRegistry[$path]['scope']['deferred'] + $this->lockRegistry[$path]['scope']['after'];
        $this->lockRegistry[$path]['scope'] = null;
        if ($op !== null) {
            $this->finishOperation($dbname, $path, $op, null);
        }
        foreach ($deferred as $job => $work) {
            try {
                $this->runWriteScope($dbname, $path, function () use ($dbname, $job, $work) {
                    return $this->runIndependent($dbname, $job, $work);
                }, null);
            } catch (\Throwable $e) {

                $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'deferred-failed', 'job' => $job, 'error' => $e->getMessage()]);
                break;
            }
            $this->cache->evictBetweenSegments();
        }
        return $result;
    }




    private function finishOperation($dbname, $path, $op, ?\Throwable $e)
    {
        if ($op === 'transaction') {

            foreach ($this->lockRegistry[$path]['syncs'] ?? [] as $kind => $ok) {
                $this->txn['syncs'][$kind] = ($this->txn['syncs'][$kind] ?? true) && $ok;
            }
            $this->txn['pending'] = $this->txn['pending'] || !empty($this->lockRegistry[$path]['pendingRecovery']);
            return;
        }
        $syncs = [];
        if (isset($this->lockRegistry[$path]['syncs'])) {
            $syncs = $this->lockRegistry[$path]['syncs'];
            unset($this->lockRegistry[$path]['syncs']);
        }
        if (!$this->lockRegistry[$path]['wrote']) {
            return;
        }
        if ($e === null) {
            $this->sync->finishOperation($op, $dbname, $syncs, 'committed');
        } else {


            $more = empty($this->lockRegistry[$path]['pendingRecovery']) ? [] : ['pendingRecovery' => true];
            $this->sync->finishOperation($op, $dbname, $syncs, $e->getCode() === \noneDB::OUTCOME_UNKNOWN ? 'unknown' : 'rolled_back', $e->getMessage(), $more);
        }
    }





    private function rollbackScope($dbname, $path, \Throwable $e)
    {
        if (isset($this->lockRegistry[$path]['scope']['journal']['id'])) {
            $this->rollbackJournaled($dbname, $path, $e);
        }
        $marks = $this->lockRegistry[$path]['scope']['marks'];
        $derived = $this->lockRegistry[$path]['scope']['derived'];
        $deletedBefore = $this->lockRegistry[$path]['scope']['counters'];
        $ran = isset($this->lockRegistry[$path]['scope']['ran']);
        $this->lockRegistry[$path]['scope'] = null;



        $refused = !$this->lockRegistry[$path]['wrote'];
        $this->lockRegistry[$path][$refused ? 'refused' : 'rolledBack'] = true;
        $failed = [];
        $pastCuts = $this->checkpoints->linesPastCuts($marks);




        foreach ($derived as $file => $unused) {
            try {
                clearstatcache(true, $file);
                if (!$this->io->fsUnlink($file) && file_exists($file)) {
                    $failed[] = $file;
                }
            } catch (\Throwable $t) {
                $failed[] = $file;
            }
        }
        foreach ($marks as $file => $mark) {
            try {
                if (!$this->truncateBack($file, $mark)) {
                    $failed[] = $file;
                }
            } catch (\Throwable $t) {
                $failed[] = $file;
            }
        }




        $written = !$ran && empty($failed) && $e->getCode() !== \noneDB::OUTCOME_UNKNOWN ? $this->cache->segmentsOf($dbname, array_keys($marks)) : null;
        if (!$refused) {
            $this->checkpoints->dropUndone($dbname, $written, $marks, $pastCuts);
            if ($written !== null) {
                $this->lockRegistry[$path]['undone'] = true;
            }
        }
        if (!empty($failed) || ($e->getCode() === \noneDB::OUTCOME_UNKNOWN && $this->lockRegistry[$path]['wrote'])) {


            $this->lockRegistry[$path]['flags']['j']['*'] = true;
            try {
                $this->locks->saveLockState($path);
            } catch (\Throwable $ignored) {
            }
            if (!empty($failed)) {
                throw new \RuntimeException("noneDB: a write to database '{$dbname}' failed and could not be undone: the outcome is unknown, the database is recovered on its next access", \noneDB::OUTCOME_UNKNOWN, $e);
            }
        }
        if (!empty($marks) && $this->segments->isSharded($dbname)) {
            try {
                $this->shardMeta->recountMeta($dbname, $deletedBefore, $written);
                if ($e instanceof \noneDB\Internal\Core\WriteRejected) {


                    $this->locks->closePendingIndexes($path);
                }
            } catch (\Throwable $ignored) {

            }
        }
        throw $e;
    }







    private function rollbackJournaled($dbname, $path, \Throwable $e)
    {
        $scope = $this->lockRegistry[$path]['scope'];
        if ($this->txn !== null && $this->txn['state'] !== 'open') {



            $this->lockRegistry[$path]['scope'] = null;
            throw $e;
        }
        $this->lockRegistry[$path]['rolledBack'] = true;
        if (!empty($scope['journal']['committing'])) {



            try {
                $this->txnJournal->rearm($dbname, $path);
            } catch (\Throwable $t) {
                $this->lockRegistry[$path]['scope'] = null;
                $this->cache->invalidateDbCaches($dbname);
                throw new \RuntimeException("noneDB: the commit of a write to database '{$dbname}' failed and its state record could not be written again: the outcome is unknown, read the state again", \noneDB::OUTCOME_UNKNOWN, $e);
            }
        }
        $pastCuts = $this->checkpoints->linesPastCuts($scope['marks']);
        $done = true;
        try {
            foreach ($scope['derived'] as $file => $unused) {
                clearstatcache(true, $file);
                $done = ($this->io->fsUnlink($file) || !file_exists($file)) && $done;
            }
            foreach ($scope['marks'] as $file => $mark) {
                $done = $this->truncateBack($file, $mark) && $done;
            }
        } catch (\Throwable $t) {
            $done = false;
        }
        $this->lockRegistry[$path]['scope'] = null;


        $written = $done && !isset($scope['ran']) ? $this->cache->segmentsOf($dbname, array_keys($scope['marks'])) : null;
        $this->checkpoints->dropUndone($dbname, $written, $scope['marks'], $pastCuts);
        $this->locks->dropElsewhere($dbname, $path);
        if ($done) {
            try {
                if (!empty($scope['marks']) && $this->segments->isSharded($dbname)) {
                    $this->shardMeta->recountMeta($dbname, $scope['counters'], $written);
                }
                $this->txnJournal->close($dbname, $path);
            } catch (\Throwable $t) {
                $done = false;
            }
        }
        if (!$done) {
            $this->lockRegistry[$path]['pendingRecovery'] = true;
        } elseif ($written !== null) {
            $this->lockRegistry[$path]['undone'] = true;
        }
        throw $e;
    }




    private function truncateBack($file, array $mark)
    {
        list($size, $dev, $ino) = $mark;
        $this->locks->noteWrite($file);
        $fp = @fopen($file, 'r+b');
        if ($fp === false) {
            clearstatcache(true, $file);
            return $size === 0 && !file_exists($file);
        }
        try {
            $stat = fstat($fp);
            if ($stat === false || ($ino && ($stat['ino'] !== $ino || $stat['dev'] !== $dev))) {
                return false;
            }
            return $stat['size'] <= $size || (ftruncate($fp, $size) && $this->sync->syncUndo($fp, $file));
        } finally {
            fclose($fp);
            clearstatcache(true, $file);
        }
    }






    public function markScopeFile($dbname, $file, $size, $fp)
    {
        $lock = $this->locks->getLockPath($dbname);
        if (isset($this->lockRegistry[$lock]['scope']) && !isset($this->lockRegistry[$lock]['scope']['marks'][$file])) {
            if (isset($this->lockRegistry[$lock]['scope']['journal']) && !$this->lockRegistry[$lock]['scope']['independent']) {
                $this->txnJournal->noteFile($dbname, $lock, $file, $size, $fp);
            }
            $stat = fstat($fp);
            $this->lockRegistry[$lock]['scope']['marks'][$file] = [$size, $stat ? $stat['dev'] : 0, $stat ? $stat['ino'] : 0];
        }
    }






    public function noteSegment($dbname, $shardId): bool
    {
        $lock = $this->locks->getLockPath($dbname);
        $file = $this->segments->segDataPath($dbname, $shardId);
        if (isset($this->lockRegistry[$lock]['scope']['marks'][$file])) {
            return true;
        }
        clearstatcache(true, $file);
        $fp = @fopen($file, 'rb');
        if ($fp === false) {
            if (file_exists($file)) {
                return false;
            }

            $this->txnJournal->noteFile($dbname, $lock, $file, 0, null);
            $this->lockRegistry[$lock]['scope']['marks'][$file] = [0, 0, 0];
            return true;
        }
        try {
            $stat = fstat($fp);
            $size = $stat === false ? -1 : $stat['size'];
            if ($size < 0 || ($size > 0 && (fseek($fp, $size - 1) !== 0 || fread($fp, 1) !== "\n"))) {
                return false;
            }
            $this->txnJournal->noteFile($dbname, $lock, $file, $size, $fp);
            $this->lockRegistry[$lock]['scope']['marks'][$file] = [$size, $stat['dev'], $stat['ino']];
            return true;
        } finally {
            fclose($fp);
        }
    }





    public function journalOpen($dbname)
    {
        $scope = $this->lockRegistry[$this->locks->getLockPath($dbname)]['scope'] ?? null;
        return isset($scope['journal']['id']) && !$scope['independent'];
    }






    public function noteDerivedFile($path)
    {
        foreach ($this->lockRegistry as $lock => $entry) {
            if (empty($entry['scope']['marks']) || strncmp($path, $lock, strlen($lock) - 4) !== 0) {
                continue;
            }
            $in = basename(dirname($path));
            $name = basename($path);
            $dot = strpos($name, '.');
            if ($in === 'segments') {
                $data = substr($path, 0, -4) . '.jsonl';
            } elseif (($in === 'indexes' || $in === 'spatial') && strpos($name, '.', $dot + 1) !== false) {
                $data = dirname($path, 2) . '/segments/' . substr($name, 0, $dot) . '.jsonl';
            } elseif ($in === 'indexes' || $in === 'spatial') {
                $data = null;
            } else {
                return;
            }
            if (($data === null || isset($entry['scope']['marks'][$data])) && !isset($entry['scope']['derived'][$path])) {
                if (isset($entry['scope']['journal']['id'])) {
                    $this->txnJournal->noteDerived($entry['dbname'], $lock, $path);
                }
                $this->lockRegistry[$lock]['scope']['derived'][$path] = true;
            }
            return;
        }
    }





    public function noteDeletedCounters($dbname, $shardId, $deleted, $deletedCount)
    {
        $path = $this->locks->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path]['scope'])) {
            return;
        }
        if ($this->lockRegistry[$path]['scope']['counters'] === null) {
            $this->lockRegistry[$path]['scope']['counters'] = ['deletedCount' => (int)$deletedCount, 'deleted' => []];
        }
        if (!isset($this->lockRegistry[$path]['scope']['counters']['deleted'][$shardId])) {
            $this->lockRegistry[$path]['scope']['counters']['deleted'][$shardId] = (int)$deleted;
        }
    }





    public function runIndependent($dbname, $job, callable $work)
    {
        $path = $this->locks->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path]['scope'])) {
            return $work();
        }
        if (!empty($this->lockRegistry[$path]['scope']['marks'])) {
            if (!isset($this->lockRegistry[$path]['scope']['deferred'][$job])) {
                $this->lockRegistry[$path]['scope']['deferred'][$job] = $work;
            }
            return null;
        }
        $was = $this->lockRegistry[$path]['scope']['independent'];
        $this->lockRegistry[$path]['scope']['independent'] = true;
        $this->lockRegistry[$path]['scope']['ran'] = true;
        try {
            $result = $work();
            $this->commitIndependentStep($dbname);
            return $result;
        } finally {
            if (isset($this->lockRegistry[$path]['scope'])) {
                $this->lockRegistry[$path]['scope']['independent'] = $was;
            }
        }
    }






    public function deferAfterCommit($dbname, $job, callable $work)
    {
        $path = $this->locks->getLockPath($dbname);
        if (isset($this->lockRegistry[$path]['scope']) && !isset($this->lockRegistry[$path]['scope']['after'][$job])) {
            $this->lockRegistry[$path]['scope']['after'][$job] = $work;
        }
    }




    public function inWriteScope($dbname)
    {
        return isset($this->lockRegistry[$this->locks->getLockPath($dbname)]['scope']);
    }







    public function refuseInUncommittedWrite($dbname, $operation)
    {
        $entry = $this->lockRegistry[$this->locks->getLockPath($dbname)] ?? null;
        $scope = $entry['scope'] ?? null;
        if ($scope !== null && (!empty($scope['marks']) || $entry['depth'] > 1) && empty($scope['independent'])) {
            throw new \LogicException("noneDB: {$operation}() can't run inside a write to database '{$dbname}' that hasn't committed yet (it replaces or deletes data files, which the write's rollback couldn't undo); call it after that write");
        }
    }






    public function refuseUncommittedFile($file, $operation)
    {
        foreach ($this->lockRegistry as $entry) {
            if (isset($entry['scope']['marks'][$file]) && empty($entry['scope']['independent'])) {
                throw new \LogicException("noneDB: {$operation} of " . basename($file) . " refused: it holds appends of database '{$entry['dbname']}' that aren't committed yet");
            }
        }
    }




    public function commitIndependentStep($dbname)
    {
        $path = $this->locks->getLockPath($dbname);
        if (!empty($this->lockRegistry[$path]['scope']['independent'])) {
            $this->lockRegistry[$path]['scope']['marks'] = [];
        }
    }
}
}
namespace noneDB\Internal\Recovery {

use function array_diff, array_keys, basename, bin2hex, clearstatcache, crc32, dirname, fclose, file_exists,
file_get_contents, filesize, fopen, fflush, fread, fseek, fstat, hash, implode, is_array, is_file, is_string, max, min,
preg_match, random_bytes, scandir, sprintf, str_pad, str_repeat, strlen, strpos, strrpos, substr, unlink;










final class TxnJournal
{

    public const HEADER = 128;

    public const LINES = 256;


    private $k;

    private $rt;

    private $dbDir;
    private $durable;
    private $lockRegistry;
    private $txn;
    private $cache;
    private $io;
    private $layout;
    private $locks;
    private $recovery;
    private $recoveryLog;
    private $segments;
    private $shardMeta;
    private $sync;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->io, $this->layout, $this->locks, $this->recovery, $this->recoveryLog, $this->segments, $this->shardMeta, $this->sync);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->dbDir = &$k->dbDir;
        $this->durable = &$k->durable;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->txn = &$rt->txn;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->recovery = null;
        $this->recoveryLog = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->sync = null;
        $this->k = null;
        $this->rt = null;
    }




    public static function headerBytes(string $id, string $epoch, int $generation): string
    {
        $text = "T1 {$id} {$epoch} {$generation}";
        return str_pad($text . ' ' . sprintf('%08x', crc32($text)), self::LINES - self::HEADER);
    }





    public static function parseHeader(string $raw): ?array
    {
        if (preg_match('/^T1 ([0-9a-f]{32}) ([0-9a-f]{8}) ([0-9]{1,9}) ([0-9a-f]{8}) *$/D', $raw, $m) !== 1
            || sprintf('%08x', crc32("T1 {$m[1]} {$m[2]} {$m[3]}")) !== $m[4]) {
            return null;
        }
        return ['id' => $m[1], 'epoch' => $m[2], 'generation' => (int)$m[3]];
    }

    private static function line(string $text): string
    {
        return $text . ' ' . sprintf('%08x', crc32($text)) . "\n";
    }


    public static function fileLine(string $id, string $segment, int $size, string $h, int $deleted): string
    {
        return self::line(substr($id, 0, 8) . " f {$segment} {$size} {$h} {$deleted}");
    }


    public static function derivedLine(string $id, string $path): string
    {
        return self::line(substr($id, 0, 8) . " d {$path}");
    }






    public static function lines(string $id, string $bytes): array
    {
        $id8 = substr($id, 0, 8);
        $lines = [];
        $offset = 0;
        while (($end = strpos($bytes, "\n", $offset)) !== false) {
            $line = substr($bytes, $offset, $end - $offset);
            $offset = $end + 1;
            $at = strrpos($line, ' ');
            if ($at === false || sprintf('%08x', crc32(substr($line, 0, $at))) !== substr($line, $at + 1)) {
                break;
            }
            $text = substr($line, 0, $at);
            if (preg_match('/^' . $id8 . ' f (main|s[0-9]{1,9}) ([0-9]{1,18}) ([0-9a-f]{8}) ([0-9]{1,18})$/D', $text, $m) === 1) {
                $lines[] = ['f', $m[1], (int)$m[2], $m[3], (int)$m[4]];
            } elseif (preg_match('#^' . $id8 . ' d (segments/(?:main|s[0-9]{1,9})\.kix|indexes/(?:main|s[0-9]{1,9})\.[a-z0-9_-]{1,40}\.fx'
                . '|indexes/[a-z0-9_-]{1,40}\.gfx|spatial/(?:main|s[0-9]{1,9})\.[a-z0-9_-]{1,40}\.rx|spatial/[a-z0-9_-]{1,40}\.grx)$#D', $text, $m) === 1) {
                $lines[] = ['d', $m[1]];
            } else {
                break;
            }
        }
        return $lines;
    }









    public function noteFile($dbname, $lock, $file, $size, $fp): void
    {
        $name = basename($file);
        if (dirname($file) . '/' !== $this->layout->genDir($dbname) . 'segments/' || substr($name, -6) !== '.jsonl') {

            throw new \LogicException("noneDB: {$name} of database '{$dbname}' is no segment and can't be written in a transaction");
        }
        $segment = substr($name, 0, -6);
        $h = '00000000';
        if ($size > 0) {

            $last = min(256, $size);
            if (fseek($fp, $size - $last) !== 0 || strlen($bytes = (string)fread($fp, $last)) !== $last) {
                throw new \RuntimeException("noneDB: cannot read {$name} of database '{$dbname}'");
            }
            $h = sprintf('%08x', crc32($bytes));
        }
        $deleted = 0;
        if ($segment !== 'main') {
            $shardId = (int)substr($segment, 1);
            $shards = $this->shardMeta->getCachedMeta($dbname)['shards'] ?? [];


            if (isset($shards[$shardId]) && (int)$shards[$shardId]['id'] === $shardId) {
                $deleted = (int)$shards[$shardId]['deleted'];
            } else {
                foreach ($shards as $shard) {
                    if ((int)$shard['id'] === $shardId) {
                        $deleted = (int)$shard['deleted'];
                        break;
                    }
                }
            }
        }
        $journal = $this->lockRegistry[$lock]['scope']['journal'];
        if (isset($journal['id'])) {
            $this->extend($dbname, $lock, self::fileLine($journal['id'], $segment, $size, $h, $deleted));
            return;
        }
        if (is_string($journal)) {
            $id = $journal;
            $this->txn['writers'][$lock] = $dbname;
        } else {
            $id = bin2hex(random_bytes(16));
        }
        $line = self::fileLine($id, $segment, $size, $h, $deleted);


        $left = $this->headerOf($lock);

        $this->lockRegistry[$lock]['scope']['journal'] = ['id' => $id, 'end' => self::LINES + strlen($line)];
        $this->lockRegistry[$lock]['flags']['m'] = true;
        $this->locks->saveLockState($lock, true, false, $this->ownHeader($dbname, $lock) . $line . "\n");
        if ($left !== null) {
            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'transaction-abandoned', 'id' => 'txn.' . $left['id']], 'txn.' . $left['id']);
        }
    }





    public function noteDerived($dbname, $lock, $path): void
    {
        $this->extend($dbname, $lock, self::derivedLine($this->lockRegistry[$lock]['scope']['journal']['id'], substr($path, strlen($this->layout->genDir($dbname)))));
    }


    private function extend($dbname, $lock, string $line): void
    {
        $at = $this->lockRegistry[$lock]['scope']['journal']['end'];
        $this->locks->writeLockArea($lock, $at, $line . "\n");
        $this->lockRegistry[$lock]['scope']['journal']['end'] = $at + strlen($line);
    }





    public function ownHeader($dbname, $lock): string
    {
        $journal = $this->lockRegistry[$lock]['scope']['journal'] ?? null;
        return isset($journal['id'])
            ? self::headerBytes($journal['id'], (string)$this->locks->registryEpoch($lock), $this->layout->generationNumber($dbname)) : '';
    }








    public function commit($dbname, $lock): void
    {
        if ($this->durable) {
            $this->syncData($lock);
        }
        $this->lockRegistry[$lock]['scope']['journal']['committing'] = true;
        $this->writeEnd($lock, false);
        $this->committed($lock);
        if ($this->durable) {
            $this->locks->syncLockState($lock);
        }
    }


    public function syncData($lock): void
    {
        $created = [];
        foreach ($this->lockRegistry[$lock]['scope']['marks'] as $file => $mark) {
            $fp = @fopen($file, 'rb');
            if ($fp === false) {
                $this->sync->noteRequired('file', false);
                throw $this->sync->failure('file', $file, false);
            }
            try {
                $this->sync->requireSync($fp, $file);
            } finally {
                fclose($fp);
            }
            if ($mark[0] === 0) {
                $created[dirname($file)] = true;
            }
        }
        foreach ($created as $dir => $unused) {
            $this->sync->requireSync(null, $dir, 'dir');
        }
    }


    public function committed($lock): void
    {
        $this->lockRegistry[$lock]['scope']['marks'] = [];
        $this->lockRegistry[$lock]['scope']['derived'] = [];
        $this->lockRegistry[$lock]['scope']['counters'] = null;
        $this->lockRegistry[$lock]['scope']['journal'] = null;
    }









    public function commitTogether(string $id, array $writers): void
    {
        if ($this->durable) {
            foreach ($writers as $lock => $dbname) {
                $this->syncData($lock);
            }
        }
        $this->createMarker($id, $writers);


        $this->txn['state'] = 'committed';
        $this->sync->requireSync(null, dirname($this->markerPath($id)), 'dir', true);
    }









    private function createMarker(string $id, array $writers): void
    {
        $databases = [];
        foreach ($writers as $lock => $dbname) {
            $databases[] = ['locator' => self::locatorOf($lock), 'databaseId' => $this->layout->readFormatRecord($dbname)['databaseId'] ?? null];
        }
        $declared = [];
        foreach ($this->txn['locks'] as $lock => $dbname) {
            $declared[] = self::locatorOf($lock);
        }
        $record = \noneDB\Internal\Storage\StoreRecord::sealRecord(['magic' => 'NONEDB4', 'kind' => 'txn', 'id' => $id, 'declared' => $declared, 'databases' => $databases]);
        $path = $this->markerPath($id);
        if (!$this->io->makeDirectory(dirname($path))) {
            throw new \RuntimeException('noneDB: cannot create ' . dirname($path));
        }
        $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
        $fp = @fopen($tmp, 'xb');
        if ($fp === false) {
            throw new \RuntimeException('noneDB: cannot create the marker of a transaction in ' . dirname($path));
        }
        $renamed = false;
        try {
            $this->io->setPermissions($tmp);
            if (!$this->io->writeAll($fp, $record, $path) || !fflush($fp)) {
                throw new \RuntimeException('noneDB: cannot write the marker of a transaction in ' . dirname($path) . ': nothing was committed');
            }
            if (!$this->sync->trySync($fp, $tmp)) {
                throw $this->sync->failure('file', $path, false);
            }
            fclose($fp);
            $fp = null;
            if (!$this->sync->renameWithRetry($tmp, $path)) {
                throw new \RuntimeException('noneDB: cannot rename the marker of a transaction into place in ' . dirname($path) . ': nothing was committed');
            }
            $renamed = true;
        } finally {
            if ($fp !== null) {
                fclose($fp);
            }
            if (!$renamed) {
                @unlink($tmp);
            }
        }
    }






    public function finish($dbname, $lock): bool
    {
        try {
            $this->writeEnd($lock, true);
        } catch (\Throwable $e) {
            return false;
        }
        return true;
    }






    public function rearm($dbname, $lock): void
    {
        $this->lockRegistry[$lock]['flags']['m'] = true;
        $this->locks->saveLockState($lock, false, true, $this->ownHeader($dbname, $lock));
    }


    public function close($dbname, $lock): void
    {
        $this->writeEnd($lock, true);
    }






    private function writeEnd($lock, $sync): void
    {
        unset($this->lockRegistry[$lock]['flags']['m']);
        try {
            $this->locks->saveLockState($lock, false, $sync, self::closedHeader());
        } catch (\Throwable $e) {
            $this->lockRegistry[$lock]['flags']['m'] = true;
            throw $e;
        }
    }







    public function discard($dbname, $lock, bool $logged = true): void
    {
        $header = $this->headerOf($lock);
        if ($header === null) {
            return;
        }
        $epoch = $this->lockRegistry[$lock]['epoch'];
        $this->lockRegistry[$lock]['epoch'] = bin2hex(random_bytes(4));
        try {
            $this->writeEnd($lock, true);
        } catch (\Throwable $e) {
            $this->lockRegistry[$lock]['epoch'] = $epoch;
            throw $e;
        }
        if ($logged) {
            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'transaction-discarded', 'id' => 'txn.' . $header['id']], 'txn.' . $header['id']);
        }
    }






    public function closeAbandoned($dbname, $lock): void
    {
        $header = $this->headerOf($lock);
        if ($header === null) {
            return;
        }
        $this->locks->saveLockState($lock, false, false, self::closedHeader());
        $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'transaction-abandoned', 'id' => 'txn.' . $header['id']], 'txn.' . $header['id']);
    }



    public function unsettled($lock): bool
    {
        return $this->headerOf($lock) !== null && (!empty($this->lockRegistry[$lock]['flags']['m']) || $this->locks->registryEpoch($lock) === null);
    }


    public static function closedHeader(): string
    {
        return str_repeat(' ', self::LINES - self::HEADER);
    }




    public function headerOf($lock): ?array
    {
        $fp = $this->lockRegistry[$lock]['fp'];
        fseek($fp, self::HEADER);
        return self::parseHeader((string)fread($fp, self::LINES - self::HEADER));
    }





    public function state($lock): ?array
    {
        $header = $this->headerOf($lock);
        if ($header === null) {
            return null;
        }
        $pending = !empty($this->lockRegistry[$lock]['flags']['m']) && $header['epoch'] === $this->locks->registryEpoch($lock);
        return ['id' => $header['id'], 'state' => $pending ? 'pending' : 'abandoned'];
    }







    public function recover($dbname, $lock): void
    {
        $state = $this->state($lock);
        if ($state === null || $state['state'] !== 'pending') {
            return;
        }
        $header = $this->headerOf($lock);
        $id = $header['id'];

        $this->layout->forgetDatabaseLayout($dbname);
        if ($this->layout->restoreTargetState($dbname) === 'absent') {


            $this->discard($dbname, $lock, false);
            return;
        }
        $generation = $this->layout->generationNumber($dbname);
        if ($header['generation'] < $generation) {

            $this->discard($dbname, $lock);
            return;
        }
        if ($header['generation'] !== $generation) {
            throw new \RuntimeException("noneDB: database '{$dbname}' has a transaction of generation {$header['generation']} to undo, its generation is {$generation}", \noneDB::FORMAT_DAMAGED);
        }
        $committed = $this->markerCommits($dbname, $id, $lock);
        if ($committed && $this->durable) {


            $this->syncMarker($id);
        }
        $epoch = $this->lockRegistry[$lock]['epoch'];
        if (!$committed) {
            $fp = $this->lockRegistry[$lock]['fp'];
            fseek($fp, self::LINES);
            $bytes = '';
            while (($chunk = (string)fread($fp, 65536)) !== '') {
                $bytes .= $chunk;
            }
            $this->undo($dbname, self::lines($id, $bytes));
            $this->recovery->removeStaleTemps($dbname);
            $this->recovery->removeStaleTemp($this->markerPath($id));
            $epoch = $this->lockRegistry[$lock]['epoch'];


            $this->lockRegistry[$lock]['epoch'] = bin2hex(random_bytes(4));
        }
        try {
            $this->writeEnd($lock, true);
        } catch (\Throwable $e) {
            $this->lockRegistry[$lock]['epoch'] = $epoch;
            throw $e;
        }
        $this->recoveryLog->logRecoveryEvent($dbname, ['action' => $committed ? 'transaction-completed' : 'transaction-rolled-back', 'id' => 'txn.' . $id], 'txn.' . $id);
        $this->removeMarkerIfUnused($id, $lock);
    }







    private function undo($dbname, array $lines): void
    {
        $gen = $this->layout->genDir($dbname);
        $cuts = [];
        $files = [];
        $deleted = [];
        foreach ($lines as $line) {
            if ($line[0] !== 'f') {
                continue;
            }
            [, $segment, $size, $h, $before] = $line;
            $file = $gen . 'segments/' . $segment . '.jsonl';
            if ($segment !== 'main') {
                $deleted[(int)substr($segment, 1)] = $before;
            }
            clearstatcache(true, $file);
            if (!is_file($file)) {
                continue;
            }
            $now = (int)filesize($file);
            if ($now < $size || ($now > $size && $this->checksumBefore($file, $size) !== $h)) {
                throw new \RuntimeException("noneDB: database '{$dbname}' has a transaction to undo, and {$segment}.jsonl is not the file it wrote to (docs/STORAGE_FORMAT.md §7.4): restore() is the way out", \noneDB::FORMAT_DAMAGED);
            }
            if ($now > $size) {
                $cuts[] = [$segment === 'main' ? null : (int)substr($segment, 1), $file, $size, $now];
            }
            $files[] = $file;
        }
        foreach ($cuts as [$shardId, $file, $size, $now]) {
            $this->recovery->quarantineAndCut($dbname, $shardId, $file, $size, $now, 'txn-undo');
        }
        if ($this->durable) {




            foreach ($files as $file) {
                $fp = @fopen($file, 'rb');
                if ($fp === false) {
                    throw $this->sync->failure('file', $file, false);
                }
                try {
                    $this->sync->requireSync($fp, $file);
                } finally {
                    fclose($fp);
                }
            }
        }
        foreach ($lines as $line) {
            if ($line[0] !== 'd') {
                continue;
            }
            $file = $gen . $line[1];
            clearstatcache(true, $file);
            if (!$this->io->fsUnlink($file) && file_exists($file)) {
                throw new \RuntimeException("noneDB: database '{$dbname}' has a transaction to undo, and its file " . basename($file) . " can't be removed");
            }
        }



        $this->cache->invalidateDbCaches($dbname);
        if ($this->segments->isSharded($dbname)) {


            $meta = $this->shardMeta->getCachedMeta($dbname, true);
            if ($meta !== null) {
                $total = (int)($meta['deletedCount'] ?? 0);
                foreach ($meta['shards'] as $shard) {
                    if (isset($deleted[(int)$shard['id']])) {
                        $total -= max(0, (int)$shard['deleted'] - $deleted[(int)$shard['id']]);
                    }
                }
                $this->shardMeta->recountMeta($dbname, ['deletedCount' => max(0, $total), 'deleted' => $deleted]);
            }
        }
    }


    private function checksumBefore($file, $size): ?string
    {
        if ($size === 0) {
            return '00000000';
        }
        $fp = @fopen($file, 'rb');
        if ($fp === false) {
            return null;
        }
        $start = max(0, $size - 256);
        fseek($fp, $start);
        $bytes = (string)fread($fp, $size - $start);
        fclose($fp);
        return strlen($bytes) === $size - $start ? sprintf('%08x', crc32($bytes)) : null;
    }








    public static function transactionId(array $locks): string
    {
        $locators = [];
        foreach ($locks as $lock) {
            $locators[] = self::locatorOf($lock);
        }
        return bin2hex(random_bytes(8)) . self::digestOf($locators);
    }


    private static function digestOf(array $locators): string
    {
        return substr(hash('sha256', 'nonedb4/txn/' . implode(' ', $locators)), 0, 16);
    }

    private static function locatorOf(string $lock): string
    {
        return substr(basename(dirname($lock)), 0, 32);
    }


    public function markerPath(string $id): string
    {
        return $this->dbDir . '.nonedb-maintenance/txn/' . $id;
    }












    private function markerCommits($dbname, string $id, $lock): bool
    {
        $path = $this->markerPath($id);
        $raw = @file_get_contents($path);
        if ($raw === false) {
            clearstatcache(true, $path);
            if (!file_exists($path)) {
                return false;
            }
            throw new \RuntimeException("noneDB: cannot read {$path}, the marker of the transaction database '{$dbname}' has to settle: nothing was changed");
        }
        $record = self::markerRecord($raw, $id);
        if ($record === null) {
            return false;
        }
        $this->checkRecord($dbname, $id, $lock, $record);
        return true;
    }









    private function checkRecord($dbname, string $id, $lock, array $record): void
    {
        $declared = self::declaredOf($record, $id);
        $written = [];
        foreach (is_array($record['databases'] ?? null) ? $record['databases'] : [] as $database) {
            $written[(string)($database['locator'] ?? '')] = $database['databaseId'] ?? null;
        }
        $locator = self::locatorOf($lock);
        $problem = null;
        if ($declared === null) {
            $problem = 'its list of the databases of the transaction is not the one of its id';
        } elseif (array_diff(array_keys($written), $declared) !== []) {
            $problem = 'it lists a database the transaction did not name';
        } elseif (($written[$locator] ?? null) !== ($this->layout->readFormatRecord($dbname)['databaseId'] ?? null)) {
            $problem = 'it does not list this database';
        } else {
            foreach (array_diff($declared, array_keys($written)) as $other) {
                $header = $this->locks->readWhileHeld(function () use ($other) {
                    return $this->lockHeader($this->dbDir . $other . '.ndb4/LOCK');
                }, "the lock file of {$other}.ndb4, a database of the transaction database '{$dbname}' has to settle (nothing was changed)");
                if (($header['id'] ?? null) === $id) {
                    $problem = "{$other}.ndb4 holds the transaction, and it does not list it";
                    break;
                }
            }
        }
        if ($problem !== null) {
            throw new \RuntimeException("noneDB: the marker of the transaction database '{$dbname}' has to settle contradicts the databases: {$problem}; nothing was changed", \noneDB::FORMAT_DAMAGED);
        }
    }





    private static function declaredOf(array $record, string $id): ?array
    {
        $declared = $record['declared'] ?? null;
        if (!is_array($declared)) {
            return null;
        }
        foreach ($declared as $locator) {
            if (!is_string($locator) || preg_match('/^[0-9a-f]{32}$/D', $locator) !== 1) {
                return null;
            }
        }
        return self::digestOf($declared) === substr($id, 16) ? $declared : null;
    }


    private static function markerRecord(string $raw, string $id): ?array
    {
        $record = \noneDB\Internal\Storage\StoreRecord::openRecord($raw, 'txn');
        return $record !== null && ($record['id'] ?? null) === $id ? $record : null;
    }





    private function syncMarker(string $id): void
    {
        $path = $this->markerPath($id);
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            $this->sync->noteRequired('file', false);
            throw $this->sync->failure('file', $path, false);
        }
        try {
            $this->sync->requireSync($fp, $path);
        } finally {
            fclose($fp);
        }
        $this->sync->requireSync(null, dirname($path), 'dir');
        $this->sync->requireSync(null, dirname($path, 2), 'dir');
        $this->sync->requireSync(null, dirname($path, 3), 'dir');
    }











    public function removeMarkerIfUnused(string $id, ?string $done = null): void
    {
        $raw = @file_get_contents($this->markerPath($id));
        if ($raw === false) {
            return;
        }
        $record = self::markerRecord($raw, $id);
        if ($record !== null) {
            $declared = self::declaredOf($record, $id);
            if ($declared === null) {
                return;
            }
            foreach ($declared as $locator) {
                $path = $this->dbDir . $locator . '.ndb4/LOCK';
                if ($path !== $done && !$this->needsNoMarker($id, $path)) {
                    return;
                }
            }
        }
        $this->removeMarker($id);
    }






    private function needsNoMarker(string $id, string $path): bool
    {
        return $this->throughLockFile($path, true, function ($header, $fp) use ($id, $path) {
            return $header !== false && ($header['id'] ?? null) !== $id && (!$this->durable || $this->sync->syncHandle($fp, $path) === true);
        });
    }


    private function lockHeader(string $path)
    {
        return $this->throughLockFile($path, null, function ($header) {
            return $header;
        });
    }







    private function throughLockFile(string $path, $absent, callable $then)
    {
        $fp = $this->lockRegistry[$path]['fp'] ?? null;
        $held = $fp !== null;
        if (!$held) {
            clearstatcache(true, $path);
            if (!is_file($path)) {
                return $absent;
            }
            $fp = @fopen($path, 'rb');
            if ($fp === false) {
                return $then(false, null);
            }
        }
        try {
            return $then($this->headerThrough($fp), $fp);
        } finally {
            if (!$held) {
                fclose($fp);
            }
        }
    }






    public function removeUnnamedMarkers(): void
    {
        $this->recovery->removeStaleTemp($this->dbDir . '.nonedb-maintenance/txn/');
        foreach (@scandir($this->dbDir . '.nonedb-maintenance/txn') ?: [] as $id) {
            if (preg_match('/^[0-9a-f]{32}$/D', (string)$id) === 1) {
                $this->removeMarkerIfUnused($id);
            }
        }
    }






    public static function openLockFile(string $path)
    {
        return is_file($path) ? @fopen($path, 'rb') : false;
    }








    public function headerThrough($fp)
    {
        $length = min((int)fstat($fp)['size'], self::LINES) - self::HEADER;
        if ($length <= 0) {
            return null;
        }
        $raw = fseek($fp, self::HEADER) === 0 ? (string)@fread($fp, $length) : '';
        return strlen($raw) < $length ? false : self::parseHeader($raw);
    }

    public function removeMarker(string $id): void
    {
        $this->io->fsUnlink($this->markerPath($id));
    }
}
}
namespace noneDB\Internal\Rules {

use noneDB\Internal\Core\WriteRejected;
use noneDB\Internal\Storage\Segments;
use noneDB\Internal\Storage\StoreRecord;

use function array_is_list, array_key_exists, array_keys, array_unique, array_values, count, file_exists,
file_get_contents, in_array, is_array, is_file, is_int, is_string, var_export;








final class Rules
{

    public const NONE = ['unique' => [], 'ttl' => null, 'schema' => null];


    private $k;

    private $rt;

    private $autoCreateDB;
    private $metaCache;
    private $buffer;
    private $db;
    private $fieldIndex;
    private $fieldIndexApi;
    private $io;
    private $layout;
    private $locks;
    private $records;
    private $segments;
    private $ttl;
    private $unique;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->db, $this->fieldIndex, $this->fieldIndexApi, $this->io, $this->layout, $this->locks, $this->records, $this->segments, $this->ttl, $this->unique);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->metaCache = &$k->metaCache;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->db = null;
        $this->fieldIndex = null;
        $this->fieldIndexApi = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->segments = null;
        $this->ttl = null;
        $this->unique = null;
        $this->k = null;
        $this->rt = null;
    }





    public function rulesOf($dbname): array
    {
        $rules = $this->load($dbname);
        if (is_string($rules)) {
            throw new \RuntimeException(
                "noneDB: the rules of database '{$dbname}' are " . ($rules === 'unsupported'
                ? 'of a version this library doesn\'t know' : 'damaged: setRules() writes them again'),
                $rules === 'unsupported' ? \noneDB::UNSUPPORTED_FORMAT : \noneDB::FORMAT_DAMAGED
            );
        }
        return $rules;
    }




    public function fileState($dbname): string
    {
        $rules = $this->segments->dbExists($dbname) ? $this->load($dbname) : self::NONE;
        return is_string($rules) ? $rules : ($rules === self::NONE ? 'none' : 'valid');
    }





    private function load($dbname)
    {


        $path = $this->layout->genPath($dbname, 'rules');
        if (array_key_exists($path, $this->metaCache)) {
            return $this->metaCache[$path];
        }
        if (!$this->segments->dbExists($dbname)) {
            return self::NONE;
        }
        return $this->metaCache[$path] = $this->read($path);
    }




    private function read($path)
    {
        if (!is_file($path)) {
            return self::NONE;
        }
        $record = StoreRecord::openRecord(@file_get_contents($path), 'rules');
        if ($record === null) {
            return 'invalid';
        }
        if (($record['v'] ?? null) !== 1) {
            return 'unsupported';
        }
        try {
            return self::normalize(['unique' => $record['unique'] ?? null, 'ttl' => $record['ttl'] ?? null, 'schema' => $record['schema'] ?? null]);
        } catch (\InvalidArgumentException $e) {
            return 'invalid';
        }
    }





    private static function normalize($rules): array
    {
        if (!is_array($rules)) {
            throw new \InvalidArgumentException('noneDB: the rules must be an array');
        }
        \noneDB\Internal\Config\Configuration::checkNames($rules, array_keys(self::NONE), 'rule', ' of setRules()');
        $unique = $rules['unique'] ?? [];
        if (!is_array($unique) || !array_is_list($unique)) {
            throw new \InvalidArgumentException("noneDB: 'unique' must be a list of fields");
        }
        foreach ($unique as $field) {
            self::checkField($field, 'unique');
        }
        if (count(array_unique($unique)) !== count($unique)) {
            throw new \InvalidArgumentException("noneDB: 'unique' names a field twice");
        }
        $ttl = $rules['ttl'] ?? null;
        if ($ttl !== null) {
            if (!is_array($ttl) || array_keys($ttl) !== ['field', 'seconds'] && array_keys($ttl) !== ['seconds', 'field']) {
                throw new \InvalidArgumentException("noneDB: 'ttl' must be ['field' => field, 'seconds' => seconds]");
            }
            self::checkField($ttl['field'], 'ttl');
            if (!is_int($ttl['seconds']) || $ttl['seconds'] < 0) {
                throw new \InvalidArgumentException("noneDB: the seconds of 'ttl' must be a whole number of at least 0");
            }
            $ttl = ['field' => $ttl['field'], 'seconds' => $ttl['seconds']];
        }
        $schema = $rules['schema'] ?? null;
        if ($schema !== null) {
            Schema::check($schema);
        }
        return ['unique' => array_values($unique), 'ttl' => $ttl, 'schema' => $schema];
    }

    private static function checkField($field, string $rule): void
    {
        if (!is_string($field) || $field === '' || $field === 'key') {
            throw new \InvalidArgumentException("noneDB: '{$rule}' names a field that can't have a rule: " . var_export($field, true));
        }
    }







    public function setRules($dbname, $rules)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        $rules = self::normalize($rules);
        return $this->locks->withLock($dbname, true, function () use ($dbname, $rules) {
            $this->buffer->flushPendingBuffers($dbname);
            if (!$this->segments->dbExists($dbname)) {
                if ($rules === self::NONE) {
                    return ['ok' => true];
                }
                if (!$this->autoCreateDB) {
                    return ['ok' => false, 'error' => 'Database does not exist'];
                }
                $this->db->createDBUnlocked($dbname);
            }
            $refused = $this->unique->violations($dbname, $rules['unique']) ?? $this->schemaViolations($dbname, $rules['schema']);
            if ($refused !== null) {
                return ['ok' => false] + $refused;
            }
            $fields = $rules['unique'];
            if ($rules['ttl'] !== null) {
                $fields[] = $rules['ttl']['field'];
            }
            foreach (array_unique($fields) as $field) {
                if (!$this->fieldIndex->isFieldIndexed($dbname, $field)) {
                    $this->fieldIndexApi->createFieldIndexUnlocked($dbname, $field);
                }
            }
            $path = $this->layout->genPath($dbname, 'rules');
            if ($rules === self::NONE) {
                if (!$this->io->fsUnlink($path) && file_exists($path)) {

                    throw new \RuntimeException("noneDB: cannot remove the rules of database '{$dbname}'");
                }
            } elseif (!$this->io->writeFileAtomic($path, StoreRecord::sealRecord(['magic' => 'NONEDB4', 'kind' => 'rules', 'v' => 1] + $rules), 'replace')) {
                throw new \RuntimeException("noneDB: cannot write the rules of database '{$dbname}'");
            }
            $this->metaCache[$path] = $rules;
            $this->segments->noteFile($dbname, Segments::RULES, $rules !== self::NONE);
            $this->io->fsUnlink($this->layout->genPath($dbname, 'ttl.next'));
            return ['ok' => true];
        }, 'setRules');
    }




    public function getRules($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname) {
            return $this->rulesOf($dbname);
        });
    }







    public function integrityReport($dbname): array
    {
        $file = $this->fileState($dbname);
        $violations = [];
        if ($file === 'valid') {
            $rules = $this->rulesOf($dbname);
            foreach (['unique' => $this->unique->violations($dbname, $rules['unique']), 'schema' => $this->schemaViolations($dbname, $rules['schema'])] as $rule => $found) {
                if ($found !== null) {
                    $violations[] = ['rule' => $rule] + $found;
                }
            }
        }
        return ['ok' => ($file === 'none' || $file === 'valid') && $violations === [], 'file' => $file, 'violations' => $violations];
    }





    private function schemaViolations($dbname, $schema)
    {
        if ($schema === null) {
            return null;
        }
        $first = null;
        $count = 0;
        $keys = [];
        foreach ($this->segments->listSegments($dbname) as $segment) {
            foreach ($this->records->eachSegmentBatch($dbname, $segment) as $batch) {
                foreach ($batch as $key => $record) {
                    $violation = Schema::violation($schema, $record);
                    if ($violation !== null) {
                        $first = $first ?? "schema: record {$key}: {$violation}";
                        $count++;
                        if (count($keys) < 10) {
                            $keys[] = $key;
                        }
                    }
                }
            }
        }
        return $first === null ? null : ['error' => $first, 'violations' => $count, 'keys' => $keys];
    }




    public function usesField($dbname, $field): bool
    {
        $rules = $this->rulesOf($dbname);
        return in_array((string)$field, $rules['unique'], true) || ($rules['ttl']['field'] ?? null) === (string)$field;
    }









    public function checkWrite($dbname, array $old, array $new, bool $insert): void
    {

        $rules = $this->metaCache[$this->layout->genPath($dbname, 'rules')] ?? null;
        if ($rules === self::NONE) {
            return;
        }
        if (!is_array($rules)) {
            $rules = $this->rulesOf($dbname);
            if ($rules === self::NONE) {
                return;
            }
        }
        if ($rules['schema'] !== null) {
            foreach ($new as $k => $record) {
                $violation = Schema::violation($rules['schema'], $record);
                if ($violation !== null) {
                    throw new WriteRejected('schema: record ' . ($insert ? "#{$k}" : $k) . ": {$violation}");
                }
            }
        }
        if ($rules['unique'] !== []) {
            $this->unique->check($dbname, $rules['unique'], $old, $new, $insert);
        }
        if ($rules['ttl'] !== null) {
            $this->ttl->noteWrites($dbname, $rules['ttl'], $new);
        }
    }
}
}
namespace noneDB\Internal\Rules {

use noneDB\Internal\Query\Values;

use function array_is_list, array_key_exists, array_keys, array_merge, count, implode, in_array, is_array, is_bool,
is_finite, is_float, is_int, is_string, preg_match, preg_match_all, preg_replace, var_export;







final class Schema
{
    private const MEMBERS = ['required', 'fields', 'additional'];
    private const CONSTRAINTS = ['type', 'enum', 'min', 'max', 'minLength', 'maxLength', 'minItems', 'maxItems', 'pattern'];





    public static function check($schema): void
    {
        if (!is_array($schema)) {
            throw new \InvalidArgumentException('noneDB: a schema must be an array');
        }
        foreach (array_keys($schema) as $member) {
            if (!in_array($member, self::MEMBERS, true)) {
                throw new \InvalidArgumentException("noneDB: unknown schema member '{$member}' (the members are: " . implode(', ', self::MEMBERS) . ')');
            }
        }
        if (array_key_exists('required', $schema)) {
            if (!is_array($schema['required']) || !array_is_list($schema['required'])) {
                throw new \InvalidArgumentException("noneDB: the schema's 'required' must be a list of fields");
            }
            foreach ($schema['required'] as $path) {
                self::checkPath($path, 'required');
            }
        }
        if (array_key_exists('fields', $schema)) {
            if (!is_array($schema['fields'])) {
                throw new \InvalidArgumentException("noneDB: the schema's 'fields' must map fields to their constraints");
            }
            foreach ($schema['fields'] as $path => $constraints) {
                self::checkPath($path, 'fields');
                self::checkConstraints((string)$path, $constraints);
            }
        }
        if (array_key_exists('additional', $schema) && !is_bool($schema['additional'])) {
            throw new \InvalidArgumentException("noneDB: the schema's 'additional' must be true or false");
        }
    }

    private static function checkPath($path, string $member): void
    {
        if (!is_string($path) || $path === '' || $path === 'key') {
            throw new \InvalidArgumentException("noneDB: the schema's '{$member}' names a field that can't be checked: " . var_export($path, true));
        }
    }

    private static function checkConstraints(string $path, $constraints): void
    {
        if (!is_array($constraints)) {
            throw new \InvalidArgumentException("noneDB: the constraints of '{$path}' must be an array");
        }
        foreach ($constraints as $name => $value) {
            if (!in_array($name, self::CONSTRAINTS, true)) {
                throw new \InvalidArgumentException("noneDB: unknown constraint '{$name}' of '{$path}' (the constraints are: " . implode(', ', self::CONSTRAINTS) . ')');
            }
            $valid = true;
            switch ($name) {
                case 'type':
                    $types = is_array($value) ? $value : [$value];
                    $valid = $types !== [] && array_is_list($types);
                    foreach ($types as $type) {
                        $valid = $valid && in_array($type, Values::TYPES, true);
                    }
                    break;
                case 'enum':
                    $valid = is_array($value) && $value !== [] && array_is_list($value);
                    break;
                case 'min':
                case 'max':
                    $valid = is_int($value) || (is_float($value) && is_finite($value));
                    break;
                case 'pattern':
                    $valid = is_string($value) && $value !== '' && @preg_match(self::regex($value), '') !== false;
                    break;
                default:
                    $valid = is_int($value) && $value >= 0;
            }
            if (!$valid) {
                throw new \InvalidArgumentException("noneDB: invalid {$name} of '{$path}'");
            }
        }
        foreach ([['min', 'max'], ['minLength', 'maxLength'], ['minItems', 'maxItems']] as [$low, $high]) {
            if (isset($constraints[$low], $constraints[$high]) && $constraints[$low] > $constraints[$high]) {
                throw new \InvalidArgumentException("noneDB: the {$low} of '{$path}' is above its {$high}");
            }
        }
    }




    private static function regex(string $pattern): string
    {
        return '~' . preg_replace('/\\\\.(*SKIP)(*FAIL)|~/s', '\\~', $pattern) . '~u';
    }





    public static function violation(array $schema, array $record): ?string
    {
        foreach ($schema['required'] ?? [] as $path) {
            Values::fieldValue($record, $path, $found);
            if (!$found) {
                return "'{$path}' is required";
            }
        }
        foreach ($schema['fields'] ?? [] as $path => $c) {
            $value = Values::fieldValue($record, $path, $found);
            if (!$found) {
                continue;
            }
            if (isset($c['type'])) {
                $types = is_array($c['type']) ? $c['type'] : [$c['type']];
                if (!Values::hasType($value, $types)) {
                    return "'{$path}' must be of type " . implode('|', $types);
                }
            }
            if (isset($c['enum']) && !in_array($value, $c['enum'], true)) {
                return "'{$path}' must be one of the allowed values";
            }
            if (is_int($value) || is_float($value)) {
                if (isset($c['min']) && $value < $c['min']) {
                    return "'{$path}' must be at least " . $c['min'];
                }
                if (isset($c['max']) && $value > $c['max']) {
                    return "'{$path}' must be at most " . $c['max'];
                }
            } elseif (is_string($value)) {
                $length = (int)preg_match_all('/./su', $value);
                if (isset($c['minLength']) && $length < $c['minLength']) {
                    return "'{$path}' must be at least {$c['minLength']} characters";
                }
                if (isset($c['maxLength']) && $length > $c['maxLength']) {
                    return "'{$path}' must be at most {$c['maxLength']} characters";
                }
                if (isset($c['pattern']) && !Values::regexMatch(self::regex($c['pattern']), $value)) {
                    return "'{$path}' must match the pattern";
                }
            } elseif (is_array($value)) {
                if (isset($c['minItems']) && count($value) < $c['minItems']) {
                    return "'{$path}' must have at least {$c['minItems']} items";
                }
                if (isset($c['maxItems']) && count($value) > $c['maxItems']) {
                    return "'{$path}' must have at most {$c['maxItems']} items";
                }
            }
        }
        if (($schema['additional'] ?? true) === false) {
            $allowed = [];
            foreach (array_merge($schema['required'] ?? [], array_keys($schema['fields'] ?? [])) as $path) {
                $segments = Values::pathSegments($path);
                $allowed[$segments === null ? (string)$path : $segments[0]] = true;
            }
            foreach (array_keys($record) as $field) {
                if ($field !== 'key' && !isset($allowed[$field])) {
                    return "'{$field}' is not allowed";
                }
            }
        }
        return null;
    }
}
}
namespace noneDB\Internal\Rules {

use noneDB\Internal\Query\Values;

use function array_slice, count, file_get_contents, is_file, is_finite, is_float, is_int, json_encode, time;

use const JSON_PRESERVE_ZERO_FRACTION, PHP_INT_MAX;







final class Ttl
{

    public const PER_RUN = 10000;


    private $k;

    private $rt;

    private $buffer;
    private $cache;
    private $fieldIndex;
    private $io;
    private $layout;
    private $locks;
    private $records;
    private $rules;
    private $scope;
    private $segments;
    private $transaction;
    private $writer;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->cache, $this->fieldIndex, $this->io, $this->layout, $this->locks, $this->records, $this->rules, $this->scope, $this->segments, $this->transaction, $this->writer);
    }





    public function bind(): void
    {
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->cache = null;
        $this->fieldIndex = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->rules = null;
        $this->scope = null;
        $this->segments = null;
        $this->transaction = null;
        $this->writer = null;
        $this->k = null;
        $this->rt = null;
    }





    public function purgeExpired($dbname)
    {
        if ($this->rt->txn !== null && !$this->rt->txn['in']) {

            return $this->transaction->write($dbname, function () use ($dbname) {
                return $this->purgeExpired($dbname);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            if (!$this->segments->dbExists($dbname)) {
                return ['n' => 0];
            }
            $ttl = $this->rules->rulesOf($dbname)['ttl'];
            if ($ttl === null) {
                return ['n' => 0];
            }
            $this->buffer->flushPendingBuffers($dbname);
            return ['n' => $this->purge($dbname, $ttl, PHP_INT_MAX)];
        }, 'purgeExpired');
    }





    public function noteWrites($dbname, array $ttl, array $records): void
    {
        $earliest = null;
        foreach ($records as $record) {
            $at = self::expiry($record, $ttl);
            if ($at !== null && ($earliest === null || $at < $earliest)) {
                $earliest = $at;
            }
        }
        if ($earliest !== null) {
            $due = $this->due($dbname);
            if ($due !== false && ($due === null || $earliest < $due)) {
                $this->writeDue($dbname, $earliest);
            }
        }
        $this->purgeAfterCommit($dbname);
    }


    private function purgeAfterCommit($dbname): void
    {
        $this->scope->deferAfterCommit($dbname, 'ttl', function () use ($dbname) {
            $ttl = $this->rules->rulesOf($dbname)['ttl'];
            $due = $this->due($dbname);
            if ($ttl !== null && ($due === false || ($due !== null && $due <= time()))) {
                $this->purge($dbname, $ttl, self::PER_RUN);
            }
        });
    }





    private static function expiry(array $record, array $ttl)
    {
        $at = Values::fieldValue($record, $ttl['field'], $found);
        return $found && (is_int($at) || (is_float($at) && is_finite($at))) ? $at + $ttl['seconds'] : null;
    }







    private function purge($dbname, array $ttl, $limit)
    {
        $this->buffer->flushPendingBuffers($dbname);
        $now = time();
        $bound = $now - $ttl['seconds'];
        $deleted = 0;
        $next = null;
        $stopped = false;
        $done = false;
        foreach ($this->segments->listSegments($dbname) as $segment) {
            if ($done) {
                $this->cache->evictBetweenSegments();
            }
            $done = true;
            $view = $this->fieldIndex->numbersAtMost($dbname, $segment, $ttl['field'], $bound);
            if ($view === null) {

                throw new \LogicException("noneDB: the index of the TTL field of database '{$dbname}' can't be used");
            }
            [$keys, $segmentNext] = $view;
            if ($segmentNext !== null && ($next === null || $segmentNext < $next)) {
                $next = $segmentNext;
            }


            foreach ($keys === [] ? [] : $this->records->eachSegmentBatch($dbname, $segment, $keys) as $batch) {
                $expired = [];
                foreach ($batch as $key => $record) {

                    $at = self::expiry($record, $ttl);
                    if ($at !== null && $at <= $now) {
                        $expired[$key] = $record;
                    }
                }
                if ($deleted + count($expired) > $limit) {
                    $expired = array_slice($expired, 0, $limit - $deleted, true);
                    $stopped = true;
                }
                if (!empty($expired)) {
                    $deleted += $this->writer->deleteSegmentRecords($dbname, $segment, $expired);
                }
                if ($stopped) {
                    break 2;
                }
            }
        }
        if ($this->scope->journalOpen($dbname)) {


            $this->purgeAfterCommit($dbname);
        } else {
            $this->writeDue($dbname, $stopped ? $now : ($next === null ? null : $next + $ttl['seconds']));
        }
        return $deleted;
    }






    private function due($dbname)
    {
        $path = $this->layout->genPath($dbname, 'ttl.next');
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $header = $raw === false ? null : \noneDB\Internal\Storage\KeyIndex::openHeader($raw);
        if ($header === null || ($header['kind'] ?? null) !== 'ttlnext' || ($header['v'] ?? null) !== 1
            || !(($header['due'] ?? null) === null || is_int($header['due']) || is_float($header['due']))) {
            return false;
        }
        return $header['due'];
    }




    private function writeDue($dbname, $due): void
    {
        $json = (string)json_encode(['kind' => 'ttlnext', 'v' => 1, 'due' => $due], JSON_PRESERVE_ZERO_FRACTION);
        $this->io->writeDerivedFile($this->layout->genPath($dbname, 'ttl.next'), \noneDB\Internal\Storage\KeyIndex::sealHeader($json) . "\n");
    }
}
}
namespace noneDB\Internal\Rules {

use noneDB\Internal\Core\WriteRejected;
use noneDB\Internal\Query\Values;
use noneDB\Internal\Storage\RecordIO;

use function array_keys, array_slice, ceil, count, crc32, in_array, is_scalar, json_encode, max, preg_match, sort,
strlen, substr;

use const JSON_PRESERVE_ZERO_FRACTION, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, SORT_NUMERIC;




final class Unique
{

    private $k;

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





    public function bind(): void
    {
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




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









    public function check($dbname, array $fields, array $old, array $new, bool $insert): void
    {
        foreach ($fields as $field) {
            $values = [];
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
                    if ($insert || !isset($new[$key])) {
                        throw new WriteRejected("unique: '{$field}' already holds " . self::shown($value));
                    }
                }
            }
        }
    }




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






    private function holders($dbname, $field, $value, string $id): array
    {
        $shards = $this->segments->isSharded($dbname) ? $this->globalFieldIndex->targetShardsFromGlobalIndex($dbname, [$field => $value], true) : null;
        if ($shards === []) {
            return [];
        }
        $present = $this->segments->listSegments($dbname);
        $keys = [];
        foreach ($shards ?? $present as $segment) {
            if ($shards !== null && !in_array($segment, $present, true)) {
                continue;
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







    public function violations($dbname, array $fields): ?array
    {
        $broken = [];
        $first = null;
        $budget = \noneDB\Internal\Cache\CacheManager::cacheLimitBytes();
        foreach ($fields as $field) {
            $live = 0;
            foreach ($this->segments->listSegments($dbname) as $segment) {
                $index = $this->checkpoints->readJsonlIndex($dbname, $segment);
                $live += $index === null ? 0 : \noneDB\Internal\Storage\KeyIndex::count($index);
            }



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
}
namespace noneDB\Internal\Sharding {

use function array_flip, array_intersect_key, array_keys, bin2hex, fclose, fgets, file_get_contents, fopen, intdiv,
is_file, max, min, random_bytes, range, strlen, substr;




final class LayoutSwitch
{

    private $k;

    private $rt;

    private $buffer;
    private $checkpoints;
    private $fieldIndex;
    private $io;
    private $layout;
    private $locks;
    private $records;
    private $recovery;
    private $scope;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->checkpoints, $this->fieldIndex, $this->io, $this->layout, $this->locks, $this->records, $this->recovery, $this->scope, $this->segments);
    }





    public function bind(): void
    {
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->buffer = null;
        $this->checkpoints = null;
        $this->fieldIndex = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->recovery = null;
        $this->scope = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }









    public function convertToSharded($dbname)
    {
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            if ($this->segments->isSharded($dbname)) {
                return true;
            }
            $singlePath = $this->segments->getDataPath($dbname);
            $this->scope->refuseUncommittedFile($singlePath, 'The switch to shards');
            $this->buffer->flushPendingBuffers($dbname);

            $index = $this->checkpoints->readJsonlIndex($dbname, null);
            if ($index === null) {
                return false;
            }
            $live = \noneDB\Internal\Storage\KeyIndex::count($index);
            $maxKey = \noneDB\Internal\Storage\KeyIndex::maxKey($index);
            $size = $this->segments->shardSizeOf($dbname);
            $nextKey = max((int)$index['n'], $maxKey + 1);
            $numShards = max(1, intdiv(max($nextKey, 1) - 1, $size) + 1);
            $manifest = $this->fieldIndex->getIndexManifest($dbname);
            $format = $this->layout->readFormatRecord($dbname);

            $rulesPath = $this->layout->genPath($dbname, 'rules');
            $rules = is_file($rulesPath) ? file_get_contents($rulesPath) : null;
            unset($index);

            $this->layout->switchGeneration($dbname, function ($dir, $generation) use ($dbname, $numShards, $size, $nextKey, $maxKey, $live, $manifest, $format, $rules) {
                $this->layout->writeGenerationMetadata($dbname, $generation, $this->layout->identityOf($format), 'sharded');
                $meta = \noneDB\Internal\Sharding\ShardMeta::newShardMeta($size, $nextKey);
                $meta['totalRecords'] = $live;
                $written = 0;

                for ($shardId = 0; $shardId < $numShards; $shardId++) {
                    $base = $shardId * $size;
                    $limit = min($nextKey, $base + $size);
                    $count = 0;
                    $shardIndex = $this->checkpoints->newJsonlIndex();
                    $buffer = $this->io->withExactFloats(function () use ($dbname, $base, $limit, &$shardIndex, &$count) {
                        $buffer = '';
                        $offset = 0;

                        foreach ($base < $limit ? $this->records->eachSegmentBatch($dbname, null, range($base, $limit - 1)) : [] as $batch) {
                            foreach ($batch as $key => $record) {
                                $json = $this->io->encodeRecord($record);
                                \noneDB\Internal\Storage\KeyIndex::set($shardIndex, $key, $offset, strlen($json));
                                $buffer .= $json . "\n";
                                $offset += strlen($json) + 1;
                                $count++;
                            }
                            if ($batch !== []) {

                                $shardIndex['n'] = max($shardIndex['n'], max(array_keys($batch)) - $base + 1);
                            }
                        }
                        return $buffer;
                    });
                    if ($shardId === $numShards - 1 && $nextKey - 1 > $maxKey) {


                        $buffer .= '{"__nonedb_deleted":' . ($nextKey - 1) . "}\n";
                        $shardIndex['t'] = 1;
                        $shardIndex['n'] = $nextKey - $base;
                    }
                    $shardPath = $dir . 'segments/s' . $shardId . '.jsonl';
                    if (!$this->io->writeFileAtomic($shardPath, $buffer, 'replace')) {
                        throw new \RuntimeException("noneDB: the switch of database '{$dbname}' to shards failed while writing shard {$shardId}");
                    }
                    $shardIndex['s'] = strlen($buffer);
                    $shardIndex['e'] = bin2hex(random_bytes(4));
                    $buffer = null;

                    $written += $this->countRecordLines($shardPath, $base, $base + $size);
                    $this->checkpoints->writeCheckpointFile($shardPath, $shardId, $size, $shardIndex);
                    $shardIndex = null;
                    $entry = \noneDB\Internal\Sharding\ShardMeta::newShardEntry($shardId);
                    $entry['count'] = $count;
                    $meta['shards'][] = $entry;
                }
                if ($written !== $live) {
                    throw new \RuntimeException("noneDB: the switch of database '{$dbname}' to shards could not be verified");
                }
                $json = $this->io->encodeJson($meta);
                if ($json === false || !$this->io->writeFileAtomic($dir . 'shards.json', $json . "\n", 'durable')) {
                    throw new \RuntimeException("noneDB: the switch of database '{$dbname}' to shards could not write its shard list");
                }
                if ($rules !== null && ($rules === false || !$this->io->writeFileAtomic($dir . 'rules', $rules, 'replace'))) {
                    throw new \RuntimeException("noneDB: the switch of database '{$dbname}' to shards could not copy its rules");
                }
                if (!empty($manifest['fields']) || !empty($manifest['spatial'])) {
                    $list = ['kind' => 'indexes', 'v' => 1, 'fields' => $manifest['fields'], 'spatial' => $manifest['spatial'],
                        'spatialOptions' => array_intersect_key($manifest['spatialOptions'], array_flip($manifest['spatial']))];
                    if (!$this->io->atomicWrite($dir . 'indexes.json', $list, false, 'durable')) {
                        throw new \RuntimeException("noneDB: the switch of database '{$dbname}' to shards could not write its index list");
                    }
                }
            });

            $this->fieldIndex->rebuildIndexesAfterSwitch($dbname);
            return true;
        }, 'convertToSharded');
    }




    private function countRecordLines($path, $base, $limit)
    {
        $count = 0;
        $fp = @fopen($path, 'rb');
        while ($fp !== false && ($line = fgets($fp)) !== false) {
            if (substr($line, -1) === "\n" && ($entry = $this->checkpoints->classifyLine(substr($line, 0, -1), $base, $limit)) !== null && $entry[0] === 'r') {
                $count++;
            }
        }
        if ($fp !== false) {
            fclose($fp);
        }
        return $count;
    }
}
}
namespace noneDB\Internal\Sharding {

use function count;




final class ShardInfo
{

    private $k;

    private $rt;

    private $checkpoints;
    private $layout;
    private $locks;
    private $segments;
    private $shardMeta;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->checkpoints, $this->layout, $this->locks, $this->segments, $this->shardMeta);
    }





    public function bind(): void
    {
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->checkpoints = null;
        $this->layout = null;
        $this->locks = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->k = null;
        $this->rt = null;
    }










    public function getShardInfo($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname) {
            return $this->getShardInfoUnlocked($dbname);
        });
    }




    public function getShardInfoUnlocked($dbname)
    {
        if (!$this->segments->dbExists($dbname)) {
            return false;
        }
        if (!$this->segments->isSharded($dbname)) {
            $index = $this->checkpoints->readJsonlIndex($dbname, null);
            if ($index === null) {
                return false;
            }
            return array(
                "sharded" => false,
                "shards" => 0,
                "totalRecords" => \noneDB\Internal\Storage\KeyIndex::count($index),
                "shardSize" => $this->segments->shardSizeOf($dbname),
                "nextKey" => (int)$index['n']
            );
        }

        $meta = $this->shardMeta->getCachedMeta($dbname);
        if ($meta === null) {
            return false;
        }
        return array(
            "sharded" => true,
            "shards" => count($meta['shards']),
            "totalRecords" => (int)$meta['totalRecords'],
            "deletedCount" => (int)($meta['deletedCount'] ?? 0),
            "shardSize" => (int)$meta['shardSize'],
            "nextKey" => (int)$meta['nextKey']
        );
    }
}
}
namespace noneDB\Internal\Sharding {

use function clearstatcache, count, fclose, fgets, file_get_contents, fopen, is_array, is_file, is_int, json_decode, max,
sort, strlen, substr;




final class ShardMeta
{

    private $k;

    private $rt;

    private $metaCache;
    private $cacheGrew;
    private $cacheTick;
    private $cacheTouch;
    private $noWrites;
    private $cache;
    private $checkpoints;
    private $io;
    private $layout;
    private $locks;
    private $recoveryLog;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->io, $this->layout, $this->locks, $this->recoveryLog, $this->segments);
    }





    public function bind(): void
    {
        $rt = $this->rt;
        $this->metaCache = &$this->k->metaCache;
        $this->cacheGrew = &$rt->cacheGrew;
        $this->cacheTick = &$rt->cacheTick;
        $this->cacheTouch = &$rt->cacheTouch;
        $this->noWrites = &$rt->noWrites;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->checkpoints = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->recoveryLog = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }





    public function getMetaPath($dbname)
    {
        return $this->layout->genPath($dbname, 'shards.json');
    }








    public function readMeta($dbname)
    {
        $meta = json_decode((string)@file_get_contents($this->getMetaPath($dbname)), true);
        return is_array($meta) && ($meta['kind'] ?? null) === 'shards' && ($meta['v'] ?? null) === 1
            && is_int($meta['shardSize'] ?? null) && is_int($meta['nextKey'] ?? null)
            && isset($meta['shards']) && is_array($meta['shards']) ? $meta : null;
    }








    public function getCachedMeta($dbname, $forceRefresh = false)
    {
        $metaPath = $this->getMetaPath($dbname);

        $this->cacheTouch[$metaPath] = ++$this->cacheTick;
        if (!$forceRefresh && isset($this->metaCache[$metaPath])) {
            return $this->metaCache[$metaPath];
        }

        $meta = $this->readMeta($dbname);
        if ($meta === null) {
            clearstatcache(true, $metaPath);
            if (is_file($metaPath)) {



                if ($this->noWrites > 0) {
                    try {
                        $meta = $this->deriveShardMeta($dbname);
                        foreach ($meta['shards'] as $i => $shard) {
                            $index = $this->checkpoints->readJsonlIndex($dbname, (int)$shard['id']);
                            $meta['shards'][$i]['count'] = $index === null ? 0 : \noneDB\Internal\Storage\KeyIndex::count($index);
                            $meta['totalRecords'] += $meta['shards'][$i]['count'];
                            unset($index);
                            $this->cache->evictBetweenSegments();
                        }
                        return $meta;
                    } catch (\RuntimeException $e) {
                        return null;
                    }
                }
                $meta = $this->recoverMeta($dbname);
            }
        }
        if ($meta !== null) {
            $this->metaCache[$metaPath] = $meta;
            $this->cacheGrew = true;
            return $meta;
        }
        unset($this->metaCache[$metaPath]);
        return null;
    }







    private function recoverMeta($dbname)
    {
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            $metaPath = $this->getMetaPath($dbname);
            unset($this->metaCache[$metaPath]);
            $meta = $this->readMeta($dbname);
            clearstatcache(true, $metaPath);
            if ($meta !== null || !is_file($metaPath)) {
                return $meta;
            }
            $meta = $this->deriveShardMeta($dbname);
            $this->writeMeta($dbname, $meta, true);
            $this->recountMeta($dbname);
            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'meta-rebuilt', 'shards' => count($meta['shards']), 'shardSize' => $meta['shardSize']]);
            return $this->getCachedMeta($dbname);
        }, 'recovery');
    }






    public function deriveShardMeta($dbname)
    {
        $size = $this->segments->shardSizeOf($dbname);
        $prefix = $this->layout->genDir($dbname) . 'segments/s';
        $ids = [];
        $nextKey = 0;
        foreach ($this->segments->listFilesWithPrefix($prefix, '/^\d+\.jsonl$/') as $file) {
            $shardId = (int)substr($file, strlen($prefix));
            $ids[] = $shardId;
            $fp = @fopen($file, 'rb');
            while ($fp !== false && ($line = fgets($fp)) !== false) {
                if (substr($line, -1) === "\n" && ($entry = $this->checkpoints->classifyLine(substr($line, 0, -1), $shardId * $size, ($shardId + 1) * $size)) !== null) {
                    $nextKey = max($nextKey, $entry[1] + 1);
                }
            }
            if ($fp !== false) {
                fclose($fp);
            }
        }
        sort($ids);
        $meta = self::newShardMeta($size, $nextKey);
        foreach ($ids as $shardId) {
            $meta['shards'][] = self::newShardEntry($shardId);
        }
        return $meta;
    }




    public static function newShardMeta($size, $nextKey)
    {
        return ['kind' => 'shards', 'v' => 1, 'shardSize' => (int)$size, 'nextKey' => (int)$nextKey,
            'totalRecords' => 0, 'deletedCount' => 0, 'shards' => []];
    }

    public static function newShardEntry($shardId)
    {
        return ['id' => (int)$shardId, 'count' => 0, 'deleted' => 0];
    }








    public function writeMeta($dbname, $meta, $sync = false)
    {
        $path = $this->getMetaPath($dbname);
        $json = $this->io->encodeJson($meta);
        if ($json === false || !$this->io->writeFileAtomic($path, $json . "\n", $sync ? 'replace' : 'durable')) {
            throw new \RuntimeException("noneDB: failed to write metadata of database '{$dbname}'");
        }
        $this->metaCache[$path] = $meta;
        return true;
    }








    public function recountMeta($dbname, ?array $deleted = null, ?array $segments = null)
    {
        $meta = $this->getCachedMeta($dbname, true);
        if ($meta === null) {
            return;
        }
        $size = (int)$meta['shardSize'];
        $total = 0;
        $nextKey = 0;
        foreach ($meta['shards'] as $i => $shard) {
            if (isset($deleted['deleted'][(int)$shard['id']])) {
                $meta['shards'][$i]['deleted'] = $deleted['deleted'][(int)$shard['id']];
            }
            if ($segments !== null && !isset($segments['s' . $shard['id']])) {
                $total += (int)$shard['count'];
                continue;
            }
            $index = $this->checkpoints->readJsonlIndex($dbname, (int)$shard['id']);
            $count = $index === null ? 0 : \noneDB\Internal\Storage\KeyIndex::count($index);
            $meta['shards'][$i]['count'] = $count;
            $total += $count;
            if ($index !== null) {

                $nextKey = max($nextKey, \noneDB\Internal\Storage\KeyIndex::maxKey($index) + 1);
                if ((int)$index['n'] > 0) {
                    $nextKey = max($nextKey, (int)$shard['id'] * $size + (int)$index['n']);
                }
            }
            unset($index);
            $this->cache->evictBetweenSegments();
        }
        $meta['totalRecords'] = $total;
        if ($deleted !== null) {
            $meta['deletedCount'] = $deleted['deletedCount'];
        }
        $meta['nextKey'] = max((int)($meta['nextKey'] ?? 0), $nextKey);
        $this->writeMeta($dbname, $meta);
    }
}
}
namespace noneDB\Internal\Sharding {

use function array_column, array_diff_key, array_flip, array_keys, array_map, basename, count, date, intdiv,
max, min, preg_match, strlen, substr;




final class ShardRouter
{

    private $k;

    private $rt;

    private $fieldIndexCache;
    private $indexCache;
    private $shardFilesUpTo;
    private $spatialIndexCache;
    private $checkpoints;
    private $io;
    private $layout;
    private $locks;
    private $records;
    private $recovery;
    private $segments;
    private $shardMeta;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->checkpoints, $this->io, $this->layout, $this->locks, $this->records, $this->recovery, $this->segments, $this->shardMeta);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->fieldIndexCache = &$k->fieldIndexCache;
        $this->indexCache = &$k->indexCache;
        $this->shardFilesUpTo = &$k->shardFilesUpTo;
        $this->spatialIndexCache = &$k->spatialIndexCache;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->checkpoints = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->recovery = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->k = null;
        $this->rt = null;
    }






    public function insertShardedRecords($dbname, array $items, $keyed = null, $endKey = null)
    {
        $meta = $this->shardMeta->getCachedMeta($dbname, true);
        if ($meta === null) {
            throw new \RuntimeException("noneDB: metadata of sharded database '{$dbname}' is unreadable");
        }
        $size = (int)$meta['shardSize'];
        $nextKey = (int)$meta['nextKey'];


        if (!empty($meta['shards'])) {
            $last = max(array_map('intval', array_column($meta['shards'], 'id')));
            $lastIndex = $this->checkpoints->readJsonlIndex($dbname, $last);
            if ($lastIndex !== null) {
                $nextKey = max($nextKey, $last * $size + (int)$lastIndex['n']);
            }
        }

        $byShard = [];
        $keys = [];
        if ($keyed !== null) {
            foreach ($keyed as $key => $item) {
                $byShard[intdiv($key, $size)][$key] = $item;
                $keys[] = $key;
            }
            $nextKey = max($nextKey, (int)$endKey);
            $items = $keyed;
        } else {
            foreach ($items as $item) {
                $byShard[intdiv($nextKey, $size)][$nextKey] = $item;
                $keys[] = $nextKey;
                $nextKey++;
            }
        }


        $shardPos = [];
        foreach ($meta['shards'] as $i => $shard) {
            $shardPos[(int)$shard['id']] = $i;
        }
        $this->setOrphanShardsAside($dbname, array_keys(array_diff_key($byShard, $shardPos)));
        foreach ($byShard as $shardId => $records) {
            if (!isset($shardPos[$shardId])) {
                $meta['shards'][] = \noneDB\Internal\Sharding\ShardMeta::newShardEntry($shardId);
                $shardPos[$shardId] = count($meta['shards']) - 1;
            }
            $meta['shards'][$shardPos[$shardId]]['count'] += count($records);
        }

        foreach (array_keys($byShard) as $shardId) {
            $this->locks->markIndexesPending($dbname, $shardId, false, true);
        }
        $meta['nextKey'] = $nextKey;
        $meta['totalRecords'] = (int)$meta['totalRecords'] + count($items);
        $this->shardMeta->writeMeta($dbname, $meta);



        foreach ($byShard as $shardId => $records) {
            $index = $this->checkpoints->writableSegmentIndex($dbname, $shardId);
            if ($index === null) {
                $this->records->createJsonlDatabase($dbname, $shardId);
                $index = $this->checkpoints->writableSegmentIndex($dbname, $shardId);
            }
            $this->records->appendSegmentRecords($dbname, $shardId, $index, $records);
            $index['n'] = max((int)$index['n'], max(array_keys($records)) - $shardId * $size + 1);
            $this->checkpoints->storeSegmentIndex($dbname, $shardId, $index);
        }
        return $keys;
    }







    private function setOrphanShardsAside($dbname, array $shardIds)
    {
        if (empty($shardIds)) {
            return;
        }





        $base = $this->layout->genDir($dbname) . 'segments/s';
        $upTo = max(array_map('intval', $shardIds));
        if (isset($this->shardFilesUpTo[$base]) && min(array_map('intval', $shardIds)) > $this->shardFilesUpTo[$base]) {
            $this->shardFilesUpTo[$base] = $upTo;
            return;
        }
        $wanted = array_flip(array_map('intval', $shardIds));
        $files = [];
        foreach ($this->segments->listFilesWithPrefix($base, '/^\d+\./') as $file) {
            $shardId = (int)substr($file, strlen($base));
            $upTo = max($upTo, $shardId);
            if (isset($wanted[$shardId])) {
                $files[] = $file;
            }
        }
        $stamp = '.orphan.' . date('YmdHis');
        $moved = false;
        foreach ($files as $file) {
            if (preg_match('/\.orphan\.\d+$/', $file)) {
                continue;
            }
            if (!$moved) {
                $this->locks->bumpEpoch($dbname);
                $moved = true;
            }
            if (!$this->io->fsRename($file, $file . $stamp)) {
                throw new \RuntimeException("noneDB: could not move aside the leftover file " . basename($file) . " of database '{$dbname}'");
            }
            unset($this->indexCache[$file], $this->fieldIndexCache[$file], $this->spatialIndexCache[$file]);
        }
        $this->shardFilesUpTo[$base] = $upTo;
    }
}
}
namespace noneDB\Internal\Storage {

use function basename, clearstatcache, count, dirname, fclose, fgets, file_exists, filesize, fopen, implode, is_array,
json_decode, max, preg_match, register_shutdown_function, strlen, substr, time, trim;




final class Buffer
{

    private $k;

    private $rt;

    private $autoCreateDB;
    private $bufferAutoFlushOnShutdown;
    private $bufferCountLimit;
    private $bufferFlushInterval;
    private $bufferLastFlush;
    private $bufferSizeLimit;
    private $shutdownHandlerRegistered;
    private $bufferCounts;
    private $bufferEnds;
    private $flushingNow;
    private $lockRegistry;
    private $checkpoints;
    private $db;
    private $io;
    private $layout;
    private $locks;
    private $recovery;
    private $recoveryLog;
    private $scope;
    private $segments;
    private $shardMeta;
    private $sync;
    private $writer;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->checkpoints, $this->db, $this->io, $this->layout, $this->locks, $this->recovery, $this->recoveryLog, $this->scope, $this->segments, $this->shardMeta, $this->sync, $this->writer);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->bufferAutoFlushOnShutdown = &$k->bufferAutoFlushOnShutdown;
        $this->bufferCountLimit = &$k->bufferCountLimit;
        $this->bufferFlushInterval = &$k->bufferFlushInterval;
        $this->bufferLastFlush = &$k->bufferLastFlush;
        $this->bufferSizeLimit = &$k->bufferSizeLimit;
        $this->shutdownHandlerRegistered = &$k->shutdownHandlerRegistered;
        $this->bufferCounts = &$rt->bufferCounts;
        $this->bufferEnds = &$rt->bufferEnds;
        $this->flushingNow = &$rt->flushingNow;
        $this->lockRegistry = &$rt->lockRegistry;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->checkpoints = null;
        $this->db = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->recovery = null;
        $this->recoveryLog = null;
        $this->scope = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->sync = null;
        $this->writer = null;
        $this->k = null;
        $this->rt = null;
    }














    public function getBufferPath($dbname)
    {
        return $this->layout->genPath($dbname, 'buffer/pending.jsonl');
    }






    public function hasBuffer($bufferPath)
    {
        clearstatcache(true, $bufferPath);
        return file_exists($bufferPath) && filesize($bufferPath) > 0;
    }




    public function getBufferRecordCount($bufferPath)
    {
        clearstatcache(true, $bufferPath);
        if (!file_exists($bufferPath)) {
            return 0;
        }
        $size = filesize($bufferPath);
        if (isset($this->bufferCounts[$bufferPath]) && $this->bufferCounts[$bufferPath][0] === $size) {
            return $this->bufferCounts[$bufferPath][1];
        }
        $count = count($this->readBufferRecords($bufferPath));
        $this->bufferCounts[$bufferPath] = [$size, $count];
        return $count;
    }








    public function readBufferRecords($bufferPath, &$clean = true)
    {
        $clean = true;
        $records = [];
        $fp = @fopen($bufferPath, 'rb');
        if ($fp === false) {
            return $records;
        }
        while (($line = fgets($fp)) !== false) {
            if (substr($line, -1) !== "\n") {
                $clean = false;
                break;
            }
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $record = json_decode($line, true);
            if (is_array($record)) {
                $records[] = $record;
            } else {
                $clean = false;
            }
        }
        fclose($fp);
        return $records;
    }





    private function repairBufferTail($dbname, $bufferPath, $size)
    {
        $last = $this->checkpoints->lastNewlineIn($bufferPath, max(0, $size - 65536), $size);
        if ($last !== $size - 1) {
            if ($last < 0) {
                $last = $this->checkpoints->lastNewlineIn($bufferPath, 0, $size);
            }
            $this->recovery->quarantineAndCut($dbname, 'b', $bufferPath, $last + 1, $size);
            unset($this->bufferCounts[$bufferPath]);
        }
    }




    private function quarantineBufferRest($dbname, $file)
    {
        clearstatcache(true, $file);
        $size = (int)@filesize($file);
        if ($size > 0) {
            $quarantine = $this->recovery->quarantineBytes($dbname, 'b', $file, 0, $size);
            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'drop-buffer', 'id' => $quarantine['id'], 'file' => basename($file),
                'quarantine' => $quarantine['file'], 'bytesVerified' => true, 'powerLossDurable' => $quarantine['durable']]);
        }
    }




    private function hasPendingBuffers($dbname)
    {


        $path = $this->locks->getLockPath($dbname);
        if (isset($this->lockRegistry[$path]) && $this->lockRegistry[$path]['epoch'] !== null) {
            return !empty($this->lockRegistry[$path]['flags']['b']);
        }
        return $this->hasBuffer($this->getBufferPath($dbname)) || !empty($this->flushingFiles($dbname));
    }




    public function flushingFiles($dbname)
    {
        return $this->segments->listFilesWithPrefix($this->layout->genDir($dbname) . 'buffer/flushing.', '/^\d+\.jsonl$/');
    }





    public function flushPendingBuffers($dbname)
    {
        $base = $this->layout->dbHome($dbname);

        if (isset($this->flushingNow[$base]) || !$this->hasPendingBuffers($dbname)) {
            return 0;
        }
        return (int)$this->locks->withLock($dbname, true, function () use ($dbname, $base) {

            return $this->scope->runIndependent($dbname, 'flush', function () use ($dbname, $base) {
                if (isset($this->flushingNow[$base]) || !$this->hasPendingBuffers($dbname)) {
                    return 0;
                }
                $this->flushingNow[$base] = true;
                try {
                    return $this->flushPendingBuffersLocked($dbname);
                } finally {
                    unset($this->flushingNow[$base]);
                }
            });
        }, 'flush');
    }

    private function flushPendingBuffersLocked($dbname)
    {
        {
            $flushed = 0;
            $bufferPath = $this->getBufferPath($dbname);


            foreach ($this->flushingFiles($dbname) as $file) {
                preg_match('/flushing\.(\d+)\.jsonl$/', $file, $m);
                $flushed += $this->flushBufferFile($dbname, $file, (int)$m[1]);
            }
            if ($this->hasBuffer($bufferPath)) {
                if (!$this->segments->dbExists($dbname)) {
                    $this->db->createDBUnlocked($dbname);
                }
                $startKey = $this->nextKeyOf($dbname);
                $flushingPath = dirname($bufferPath) . '/flushing.' . $startKey . '.jsonl';
                $renamed = $this->sync->renameWithRetry($bufferPath, $flushingPath);
                try {
                    if (!$renamed) {
                        throw new \RuntimeException("noneDB: could not flush the write buffer of database '{$dbname}'");
                    }
                    $this->bufferEnds[$bufferPath] = 0;

                    $this->sync->requireSync(null, dirname($bufferPath), 'dir');
                    $flushed += $this->flushBufferFile($dbname, $flushingPath, $startKey);
                } catch (\Throwable $e) {
                    if (file_exists($flushingPath)) {




                        $this->locks->noteWrite($flushingPath);
                    }
                    throw $e;
                }
            }
            unset($this->bufferCounts[$bufferPath]);
            $this->locks->setBufferFlag($dbname, false);
            $this->bufferLastFlush[$dbname] = time();
            return $flushed;
        }
    }





    private function flushBufferFile($dbname, $file, $startKey)
    {
        $records = $this->readBufferRecords($file, $clean);
        if (!empty($records)) {
            $result = $this->writer->insertRecords($dbname, $records, $startKey);
            if (isset($result['error'])) {
                throw new \RuntimeException("noneDB: flushing the write buffer of '{$dbname}' failed: " . $result['error']);
            }
        }
        $this->scope->commitIndependentStep($dbname);
        if (!$clean) {
            $this->quarantineBufferRest($dbname, $file);
        }
        $this->io->fsUnlink($file);
        return count($records);
    }




    private function nextKeyOf($dbname)
    {
        if ($this->segments->isSharded($dbname)) {
            $meta = $this->shardMeta->getCachedMeta($dbname, true);
            return $meta === null ? 0 : (int)$meta['nextKey'];
        }
        $index = $this->checkpoints->writableSegmentIndex($dbname, null);
        if ($index === null) {
            return 0;
        }
        $this->checkpoints->releaseSegmentIndex($dbname, null, $index);
        return (int)$index['n'];
    }





    public function insertBuffered($dbname, array $encodings)
    {
        if (!$this->segments->dbExists($dbname)) {
            if (!$this->autoCreateDB) {
                return ["n" => 0, "error" => "Database does not exist"];
            }
            $this->db->createDBUnlocked($dbname);
        }
        $this->registerShutdownHandler();
        $lines = implode("\n", $encodings) . "\n";

        $bufferPath = $this->getBufferPath($dbname);



        $size = $this->bufferEnds[$bufferPath] ?? null;
        if ($size === null) {
            clearstatcache(true, $bufferPath);
            $size = (int)@filesize($bufferPath);
        }
        $known = isset($this->bufferCounts[$bufferPath]) && $this->bufferCounts[$bufferPath][0] === $size ? $this->bufferCounts[$bufferPath][1] : null;
        if ($size > 0 && $this->shouldFlushBuffer($bufferPath, $dbname, $size, $known)) {
            $this->flushPendingBuffers($dbname);
            clearstatcache(true, $bufferPath);
            $size = (int)@filesize($bufferPath);
            $known = null;
        }
        if ($size > 0 && ($this->bufferEnds[$bufferPath] ?? null) !== $size) {
            $this->repairBufferTail($dbname, $bufferPath, $size);
            clearstatcache(true, $bufferPath);
            $size = (int)@filesize($bufferPath);
            $known = null;
        }
        $count = $size === 0 ? 0 : ($known ?? (isset($this->bufferCounts[$bufferPath]) && $this->bufferCounts[$bufferPath][0] === $size
            ? $this->bufferCounts[$bufferPath][1] : $this->getBufferRecordCount($bufferPath)));
        $this->locks->setBufferFlag($dbname, true);
        if ($this->io->appendToFile($bufferPath, $lines, $dbname) === false) {
            throw new \RuntimeException("noneDB: failed to write the write buffer of database '{$dbname}'; nothing was written");
        }
        $size += strlen($lines);
        $this->bufferCounts[$bufferPath] = [$size, $count + count($encodings)];
        $this->bufferEnds[$bufferPath] = $size;
        if (!isset($this->bufferLastFlush[$dbname])) {
            $this->bufferLastFlush[$dbname] = time();
        }

        if ($this->shouldFlushBuffer($bufferPath, $dbname, $size, $count + count($encodings))) {
            $this->flushPendingBuffers($dbname);
        }
        return ["n" => count($encodings)];
    }









    private function shouldFlushBuffer($bufferPath, $flushKey, $size, $count = null)
    {
        if ($size >= $this->bufferSizeLimit) {
            return true;
        }
        if (($count ?? $this->getBufferRecordCount($bufferPath)) >= $this->bufferCountLimit) {
            return true;
        }
        if ($this->bufferFlushInterval > 0) {
            $lastFlush = $this->bufferLastFlush[$flushKey] ?? time();
            if ((time() - $lastFlush) >= $this->bufferFlushInterval) {
                return true;
            }
        }
        return false;
    }




    private function registerShutdownHandler()
    {
        if ($this->shutdownHandlerRegistered) {
            return;
        }
        if ($this->bufferAutoFlushOnShutdown) {

            $ref = \WeakReference::create($this->k);
            register_shutdown_function(static function () use ($ref) {
                $db = $ref->get();
                if ($db !== null) {
                    try {
                        $db->maintenance->flushAllBuffers();
                    } catch (\Throwable $e) {


                    }
                }
            });
            $this->shutdownHandlerRegistered = true;
        }
    }
}
}
namespace noneDB\Internal\Storage {

use function array_keys, basename, bin2hex, clearstatcache, count, crc32, end, fclose, file_exists, file_get_contents, filesize, fopen,
fread, fseek, hash, in_array, intdiv, is_array, is_file, is_int, is_string, json_decode, max, min, random_bytes,
range, sprintf, strlen, strpos, strrpos, substr, time;

use const LOCK_EX, LOCK_SH;




final class Checkpoints
{

    private $k;

    private $rt;


    private const PATHS_KEPT = 4096;





    private static $ckptPaths = [];

    private $currentGenerations;
    private $dataEpochs;
    private $fieldIndexCache;
    private $genPaths;
    private $indexCache;
    private $lockPaths;
    private $spatialIndexCache;
    private $verifiedIndexes;
    private $writableIndexes;
    private $cacheGrew;
    private $sessionCounter;
    private $cacheTick;
    private $cacheTouch;
    private $lockRegistry;
    private $metrics;
    private $noWrites;
    private $uncheckpointed;
    private $decodeDue;
    private $cache;
    private $fieldIndex;
    private $globalFieldIndex;
    private $io;
    private $locks;
    private $recovery;
    private $recoveryLog;
    private $rtree;
    private $secondary;
    private $segments;
    private $shardMeta;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->fieldIndex, $this->globalFieldIndex, $this->io, $this->locks, $this->recovery, $this->recoveryLog, $this->rtree, $this->secondary, $this->segments, $this->shardMeta);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->currentGenerations = &$k->currentGenerations;
        $this->dataEpochs = &$k->dataEpochs;
        $this->fieldIndexCache = &$k->fieldIndexCache;
        $this->genPaths = &$k->genPaths;
        $this->indexCache = &$k->indexCache;
        $this->lockPaths = &$k->lockPaths;
        $this->spatialIndexCache = &$k->spatialIndexCache;
        $this->verifiedIndexes = &$k->verifiedIndexes;
        $this->writableIndexes = &$k->writableIndexes;
        $this->cacheGrew = &$rt->cacheGrew;
        $this->sessionCounter = &$rt->sessionCounter;
        $this->cacheTick = &$rt->cacheTick;
        $this->cacheTouch = &$rt->cacheTouch;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->metrics = &$rt->metrics;
        $this->noWrites = &$rt->noWrites;
        $this->uncheckpointed = &$rt->uncheckpointed;
        $this->decodeDue = &$rt->decodeDue;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->fieldIndex = null;
        $this->globalFieldIndex = null;
        $this->io = null;
        $this->locks = null;
        $this->recovery = null;
        $this->recoveryLog = null;
        $this->rtree = null;
        $this->secondary = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->k = null;
        $this->rt = null;
    }











    public function getJsonlIndexPath($dbname, $shardId = null)
    {

        $k = $shardId ?? -1;
        $paths = $this->genPaths[$dbname] ?? null;
        if (isset($paths['kix'][$k]) && $paths['gen'] === ($this->currentGenerations[$this->lockPaths[$dbname]] ?? null)) {
            return $paths['kix'][$k];
        }
        $path = self::ckptPath($this->segments->segDataPath($dbname, $shardId));
        return $this->genPaths[$dbname]['kix'][$k] = $path;
    }




    public static function ckptPath($dataPath)
    {
        if (isset(self::$ckptPaths[$dataPath])) {
            return self::$ckptPaths[$dataPath];
        }
        if (count(self::$ckptPaths) >= self::PATHS_KEPT) {
            self::$ckptPaths = [];
        }
        return self::$ckptPaths[$dataPath] = substr($dataPath, 0, -6) . '.kix';
    }

    public function newJsonlIndex()
    {
        return KeyIndex::emptyIndex();
    }








    public function readJsonlIndex($dbname, $shardId = null, $path = null)
    {
        $path = $path ?? $this->getJsonlIndexPath($dbname, $shardId);


        if (isset($this->indexCache[$path])) {
            $this->cacheTouch[$path] = ++$this->cacheTick;
            if (isset($this->verifiedIndexes[$path])) {
                if (($this->indexCache[$path]['kb'] !== '' || empty($this->indexCache[$path]['few'])) && $this->indexCache[$path]['ses'] !== $this->sessionCounter) {



                    $this->indexCache[$path]['ses'] = $this->sessionCounter;
                    if ((++$this->indexCache[$path]['uses'] + $this->indexCache[$path]['looked']) * self::KEYS_PER_LOOKUP >= $this->indexCache[$path]['live']
                        && $this->indexCache[$path]['kb'] !== '') {
                        $this->decodeKeyIndex($path);
                    }
                }
                $this->metrics['hits']++;
                return $this->indexCache[$path];
            }


            $dataPath = $this->segments->segDataPath($dbname, $shardId);
            $index = $this->indexCache[$path];
            unset($this->indexCache[$path]);
            clearstatcache(true, $dataPath);
            $size = @filesize($dataPath);
            if ($size !== false && $size >= (int)$index['s']) {
                if ($size > (int)$index['s']) {
                    $this->replaySegment($dbname, $shardId, $index, $size);
                }
                $this->indexCache[$path] = $index;
                $this->verifiedIndexes[$path] = true;
                $this->maybeReaderCheckpoint($dbname, $shardId);
                $this->metrics['hits']++;
                return $this->indexCache[$path];
            }
        }
        return $this->loadSegmentIndex($dbname, $shardId);
    }








    private function loadSegmentIndex($dbname, $shardId)
    {
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        $path = self::ckptPath($dataPath);
        clearstatcache(true, $dataPath);
        if (!is_file($dataPath)) {
            if (file_exists($dataPath)) {
                throw new \RuntimeException("noneDB: data file of database '{$dbname}' is not a regular file: " . basename($dataPath));
            }
            return null;
        }
        $size = (int)filesize($dataPath);
        $this->metrics['misses']++;

        $checkpoint = KeyIndex::readFile($path);
        if ($checkpoint !== null) {
            $this->cache->noteIndexRead(KeyIndex::HEADER + strlen($checkpoint[1]));
            if (!$this->checkpointFits($dataPath, $checkpoint[0]['s'], $size, $checkpoint[0]['h'] ?? null)) {
                if ($this->noWrites === 0) {
                    return $this->repairSegmentIndex($dbname, $shardId);
                }
                $checkpoint = null;
            }
        }
        if ($checkpoint !== null) {
            $index = KeyIndex::fromFile($checkpoint[0], $checkpoint[1]);
            $index['ckh'] = $checkpoint[0]['h'];
        } else {
            $index = $this->newJsonlIndex();
        }
        $this->replaySegment($dbname, $shardId, $index, $size);
        $index['ses'] = $this->sessionCounter;
        $index['uses'] = 1;
        $this->indexCache[$path] = $index;
        $this->verifiedIndexes[$path] = true;
        $this->indexCache[$path]['few'] = $this->segments->segmentCount($dbname) <= Segments::FEW_SEGMENTS;
        $this->indexCache[$path]['dp'] = $dataPath;
        $this->cacheTouch[$path] = ++$this->cacheTick;
        $this->cacheGrew = true;
        if ($index['ck'] < 0) {

            $this->uncheckpointed[$this->locks->getLockPath($dbname)][$shardId === null ? 'main' : $shardId] = $shardId;
        }
        $this->maybeReaderCheckpoint($dbname, $shardId);



        if (!empty($this->indexCache[$path]['few']) && $this->indexCache[$path]['kb'] !== '') {
            if (strlen($this->indexCache[$path]['kb']) <= self::DECODE_AT_FIRST_USE && $this->sessionCounter >= 2) {
                $this->decodeKeyIndex($path);
            }
            if (isset($this->indexCache[$path]) && $this->indexCache[$path]['kb'] !== '') {
                $this->decodeDue[$this->locks->getLockPath($dbname)][$path] = true;
            }
        }
        return $this->indexCache[$path];
    }





    public function checkpointFits($dataPath, $covered, $size, $crc)
    {
        if ($covered < 0 || $covered > $size || !is_string($crc)) {
            return false;
        }
        return $this->segmentCrc($dataPath, $covered) === $crc;
    }




    public function segmentCrc($dataPath, $offset)
    {
        if ($offset === 0) {
            return sprintf('%08x', crc32(''));
        }
        $fp = @fopen($dataPath, 'rb');
        if ($fp === false) {
            return null;
        }
        $start = max(0, $offset - 256);
        fseek($fp, $start);
        $bytes = (string)fread($fp, $offset - $start);
        fclose($fp);
        return strlen($bytes) === $offset - $start && substr($bytes, -1) === "\n" ? sprintf('%08x', crc32($bytes)) : null;
    }










    public function replaySegment($dbname, $shardId, array &$index, $size, $hint = null, $report = true)
    {
        $from = (int)$index['s'];
        if ($shardId !== null) {
            $index['z'] = $this->segments->shardSizeOf($dbname);
            $index['sid'] = $shardId;
        }
        if ($size <= $from) {
            return;
        }


        $fp = @fopen($this->segments->segDataPath($dbname, $shardId), 'rb');
        if ($fp === false) {
            throw new \RuntimeException("noneDB: a data file of database '{$dbname}' can't be read");
        }
        $base = $shardId === null ? 0 : $shardId * $this->segments->shardSizeOf($dbname);
        $limit = $shardId === null ? null : $base + $this->segments->shardSizeOf($dbname);
        $p = $index['p'];
        $l = $index['l'];
        $x = $index['x'];
        unset($index['p'], $index['l'], $index['x']);
        $hasBody = $index['kb'] !== '';
        $live = $index['live'];
        $n = (int)$index['n'];
        $d = (int)$index['d'];
        $t = (int)$index['t'];
        $lines = 0;
        $oldEnds = null;
        $events = [];
        fseek($fp, $from);
        $read = $from;
        $offset = $from;
        $buffer = '';
        while ($read < $size) {
            $chunk = fread($fp, min(1048576, $size - $read));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $read += strlen($chunk);
            $buffer .= $chunk;
            $pos = 0;
            while (($newline = strpos($buffer, "\n", $pos)) !== false) {
                $json = substr($buffer, $pos, $newline - $pos);
                $lineOffset = $offset + $pos;
                $entry = $this->classifyLine($json, $base, $limit);
                if ($entry === null) {
                    if ($oldEnds === null) {
                        $oldEnds = [];
                        [$hintOffsets, $hintLengths] = $hint === null ? [[], []] : KeyIndex::locate($hint, null);
                        foreach ($hintOffsets as $k => $at) {
                            $oldEnds[(int)$at + (int)$hintLengths[$k]] = [(int)$k, (int)$at];
                        }
                        $hintOffsets = $hintLengths = null;
                    }
                    $entry = $this->salvageLine($json, $lineOffset, $oldEnds, $base, $limit);
                    $events[] = [
                        'action' => $entry === null ? 'skip-line' : 'salvaged',
                        'seg' => \noneDB\Internal\Storage\Layout::segmentName($shardId),
                        'off' => $lineOffset, 'len' => strlen($json) + 1,
                        'sha256' => hash('sha256', $json . "\n"),
                    ] + ($entry === null ? [] : ['key' => $entry[1]]);
                }
                if ($entry === null) {
                    $d++;
                } else {
                    $key = $entry[1];

                    $inBody = $hasBody && !isset($x[$key]) && KeyIndex::baseGet($index, $key) !== null;
                    $existed = isset($p[$key]) || $inBody;
                    if ($entry[0] === 't') {
                        if ($existed) {
                            unset($p[$key], $l[$key]);
                            if ($inBody) {
                                $x[$key] = true;
                            }
                            $live--;
                            $d++;
                        }
                        $t++;
                    } else {
                        if ($existed) {
                            $d++;
                        } else {
                            $live++;
                        }
                        $p[$key] = $lineOffset + $entry[2];
                        $l[$key] = $entry[3];
                        unset($x[$key]);
                    }
                    if ($key >= $base && $key - $base + 1 > $n) {
                        $n = $key - $base + 1;
                    }
                }
                $lines++;
                $pos = $newline + 1;
            }
            $offset += $pos;
            $buffer = (string)substr($buffer, $pos);
        }
        fclose($fp);
        if ($read < $size) {
            throw new \RuntimeException("noneDB: a data file of database '{$dbname}' could not be read to its end");
        }
        $index['p'] = $p;
        $index['l'] = $l;
        $index['x'] = $x;
        $index['live'] = $live;
        $index['n'] = $n;
        $index['d'] = $d;
        $index['t'] = $t;
        $index['s'] = $offset;
        $index['tl'] = (int)$index['tl'] + $lines;
        foreach ($report ? $events : [] as $event) {
            $event['id'] = $event['seg'] . '.' . $event['off'] . '.' . $event['len'] . '.' . $event['sha256'];
            unset($event['sha256']);
            $this->recoveryLog->reportRecoveryEvent($dbname, $event);
        }
    }




    public function storeSegmentIndex($dbname, $shardId, array $index)
    {
        $path = $this->getJsonlIndexPath($dbname, $shardId);
        $this->indexCache[$path] = $index;
        $this->verifiedIndexes[$path] = true;
        $this->lockRegistry[$this->locks->getLockPath($dbname)]['touched'][$shardId === null ? 'main' : $shardId] = $shardId;
    }






    public function linesPastCuts(array $marks)
    {



        $found = [];
        $budget = self::UNDO_PAST_CUT_BYTES;
        try {
            foreach ($marks as $dataPath => [$cut]) {
                $path = self::ckptPath($dataPath);
                $index = $this->indexCache[$path] ?? null;
                if ($index === null || $index['kb'] !== '' || !isset($this->verifiedIndexes[$path])
                    || (int)$index['s'] - $cut > $budget) {
                    continue;
                }
                $bytes = (string)@file_get_contents($dataPath, false, null, $cut, (int)$index['s'] - $cut);
                if (strlen($bytes) === (int)$index['s'] - $cut) {
                    $budget -= strlen($bytes);
                    $found[$path] = $bytes;
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $found;
    }












    public function dropUndone($dbname, ?array $written, array $marks, array $pastCuts)
    {
        if ($written === null) {

            $this->cache->invalidateWrittenSegments($dbname, null);
            return;
        }
        $kept = [];
        foreach ($marks as $dataPath => [$cut]) {
            $path = self::ckptPath($dataPath);
            try {
                $index = $this->indexCache[$path] ?? null;
                $header = $index === null ? null : KeyIndex::readHeader($path);
                if ($header === null || $header['s'] > $cut || $header['s'] !== $index['ck']) {
                    continue;
                }
                [$shardId, $base, $limit] = $this->rangeOf($dbname, $dataPath);
                if ($index['kb'] !== '') {
                    $fresh = KeyIndex::fromFile($header, $index['kb']);
                    $fresh['ckh'] = $header['h'];
                    $this->replaySegment($dbname, $shardId, $fresh, $cut);
                    $kept[$path] = $fresh + $index;
                    continue;
                }

                $past = [];
                $read = isset($pastCuts[$path]) && $this->eachLineOf($pastCuts[$path], $cut, $base, $limit, function (array $entry) use (&$past) {
                    $past[] = [$entry[1], $entry[0] === 't'];
                });
                if (!$read) {
                    continue;
                }
                $keys = [];
                foreach ($past as [$key]) {
                    $keys[$key] = true;
                }


                $at = [];
                $n = $header['n'];
                $between = 0;
                if ($cut - $header['s'] > self::CHECKPOINT_BYTES) {
                    continue;
                }
                $collect = function (array $entry, int $offset) use (&$at, &$n, &$between, $keys, $base) {
                    $n = max($n, $entry[1] - $base + 1);
                    $between++;
                    if (isset($keys[$entry[1]])) {
                        $at[$entry[1]] = $entry[0] === 't' ? null : [$offset + $entry[2], $entry[3]];
                    }
                };
                $bytes = (string)@file_get_contents($dataPath, false, null, $header['s'], $cut - $header['s']);
                if (strlen($bytes) !== $cut - $header['s'] || !$this->eachLineOf($bytes, $header['s'], $base, $limit, $collect)) {
                    continue;
                }
                unset($bytes);
                $body = KeyIndex::entriesAt($path, $header, array_keys($keys));
                if ($body === null) {
                    continue;
                }
                unset($this->indexCache[$path]);
                $at += $body;
                $live = [];
                foreach ($keys as $key => $unused) {
                    $live[$key] = isset($at[$key]);
                    if ($live[$key]) {
                        $index['p'][$key] = $at[$key][0];
                        $index['l'][$key] = $at[$key][1];
                    } else {
                        unset($index['p'][$key], $index['l'][$key]);
                    }
                }
                foreach ($past as [$key, $tombstone]) {
                    $index['d'] -= $live[$key] ? 1 : 0;
                    $index['t'] -= $tombstone ? 1 : 0;
                    $live[$key] = !$tombstone;
                }
                $index['n'] = $n;
                $index['s'] = $cut;
                $index['live'] = count($index['p']);
                $index['tl'] = $between;
                $kept[$path] = $index;
            } catch (\Throwable $e) {

                unset($kept[$path]);
            }
        }
        $this->cache->invalidateWrittenSegments($dbname, $written);
        foreach ($kept as $path => $index) {
            $this->indexCache[$path] = $index;
            $this->verifiedIndexes[$path] = true;
            $this->cacheTouch[$path] = ++$this->cacheTick;
        }
    }


    private function rangeOf($dbname, $dataPath)
    {
        $name = basename($dataPath);
        if ($name === 'main.jsonl') {
            return [null, 0, null];
        }
        $shardId = (int)substr($name, 1, -6);
        $size = $this->segments->shardSizeOf($dbname);
        return [$shardId, $shardId * $size, ($shardId + 1) * $size];
    }






    private function eachLineOf(string $bytes, int $from, int $base, ?int $limit, callable $fn): bool
    {
        $at = 0;
        while (($eol = strpos($bytes, "\n", $at)) !== false) {
            $entry = $this->classifyLine(substr($bytes, $at, $eol - $at), $base, $limit);
            if ($entry === null) {
                return false;
            }
            $fn($entry, $from + $at);
            $at = $eol + 1;
        }
        return $at === strlen($bytes);
    }




    private function needsCheckpoint(array $index)
    {
        return (int)$index['ck'] < 0
            || (int)$index['tl'] >= self::CHECKPOINT_LINES + intdiv($index['live'], 16)
            || (int)$index['s'] - (int)$index['ck'] >= self::CHECKPOINT_BYTES;
    }







    public function writeCheckpointFile($dataPath, $shardId, $shardSize, array $index)
    {
        $crc = $this->segmentCrc($dataPath, (int)$index['s']);
        if ($crc === null) {
            return null;
        }
        $base = $shardId === null ? 0 : $shardId * $shardSize;
        [$layout, $slots, $body, $max, $live] = KeyIndex::encodeBody($index, $base);
        $header = ['kind' => 'kix', 'v' => 1, 'layout' => $layout, 'base' => $base, 'slots' => $slots, 'live' => $live,
            'n' => (int)$index['n'], 'd' => (int)$index['d'], 't' => (int)$index['t'], 's' => (int)$index['s'], 'h' => $crc,
            'e' => $index['e'], 'created' => (int)$index['created'], 'updated' => time()];
        if ($shardId !== null) {
            $header['z'] = $shardSize;
            $header['sid'] = $shardId;
        }
        if (!$this->io->writeDerivedFile(self::ckptPath($dataPath), KeyIndex::encodeFile($header, $body))) {
            return null;
        }
        return [$layout, $slots, $body, $max, $live, $header, $base];
    }






    public function writeCheckpoint($dbname, $shardId, array &$index)
    {
        if ($this->noWrites > 0) {
            return false;
        }
        $lock = $this->locks->getLockPath($dbname);
        $exclusive = isset($this->lockRegistry[$lock]) && $this->lockRegistry[$lock]['mode'] === LOCK_EX;
        if ($index['e'] === null) {
            if (!$exclusive) {
                return false;
            }



            $this->locks->bumpEpoch($dbname);
            $index['e'] = bin2hex(random_bytes(4));
        }
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        $written = $this->writeCheckpointFile($dataPath, $shardId, $shardId === null ? null : $this->segments->shardSizeOf($dbname), $index);
        if ($written === null) {
            return false;
        }
        [$layout, $slots, $body, $max, $live, $header, $base] = $written;
        if ($index['kb'] !== '') {
            $index = KeyIndex::rebased($index, $layout, $slots, $body, $max, $base);
        }

        $index['live'] = $live;
        $index['updated'] = $header['updated'];
        $index['ck'] = (int)$index['s'];
        $index['ckh'] = $header['h'];
        $index['tl'] = 0;
        $this->indexCache[self::ckptPath($dataPath)] = $index;
        $this->dataEpochs[$dataPath] = $index['e'];
        return true;
    }




    public function checkpointTouchedSegments($dbname, $lock)
    {
        $touched = $this->lockRegistry[$lock]['touched'] ?? [];
        $segments = $touched + ($this->uncheckpointed[$lock] ?? []);
        unset($this->uncheckpointed[$lock]);
        $paths = [];
        foreach ($segments as $name => $shardId) {
            $path = $paths[$name] = $this->getJsonlIndexPath($dbname, $shardId);
            if (!isset($this->indexCache[$path], $this->verifiedIndexes[$path]) || !$this->needsCheckpoint($this->indexCache[$path])) {
                continue;
            }
            $index = $this->indexCache[$path];
            try {
                $this->writeCheckpoint($dbname, $shardId, $index);
            } catch (\Throwable $ignored) {

            }
        }
        $this->lockRegistry[$lock]['touched'] = [];
        if ($touched === [] || ($this->fieldIndexCache === [] && $this->spatialIndexCache === []) || !$this->segments->has($dbname, Segments::INDEXES)) {




            return;
        }
        foreach ($touched as $name => $shardId) {
            if (!isset($this->indexCache[$paths[$name]])) {
                continue;
            }
            try {
                $this->secondary->checkpointSegmentSecondaries($dbname, $shardId);
            } catch (\Throwable $e) {
                if ($e->getCode() === \noneDB::LOCK_FAILED) {
                    throw $e;
                }
            }
        }
    }






    private function maybeReaderCheckpoint($dbname, $shardId)
    {
        $lock = $this->locks->getLockPath($dbname);
        if ($this->noWrites > 0 || !isset($this->lockRegistry[$lock]) || $this->lockRegistry[$lock]['mode'] !== LOCK_SH) {
            return;
        }
        $path = $this->getJsonlIndexPath($dbname, $shardId);
        $index = $this->indexCache[$path];
        if ($index['e'] === null || (int)$index['ck'] < 0 || !$this->needsCheckpoint($index)) {
            return;
        }
        try {
            $this->writeCheckpoint($dbname, $shardId, $index);
        } catch (\Throwable $ignored) {
        }
    }




    public function lastNewlineIn($path, $from, $to)
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return -1;
        }
        try {
            $end = $to;
            while ($end > $from) {
                $start = max($from, $end - 65536);
                fseek($fp, $start);
                $chunk = (string)fread($fp, $end - $start);
                $pos = strrpos($chunk, "\n");
                if ($pos !== false) {
                    return $start + $pos;
                }
                $end = $start;
            }
            return -1;
        } finally {
            fclose($fp);
        }
    }








    public function repairSegmentIndex($dbname, $shardId, $secondaries = true)
    {
        return $this->locks->withLock($dbname, true, function () use ($dbname, $shardId, $secondaries) {
            $dataPath = $this->segments->segDataPath($dbname, $shardId);
            $path = self::ckptPath($dataPath);
            unset($this->indexCache[$path], $this->verifiedIndexes[$path], $this->writableIndexes[$path]);
            clearstatcache(true, $dataPath);
            if (!file_exists($dataPath)) {
                return null;
            }
            if (!is_file($dataPath)) {
                throw new \RuntimeException("noneDB: data file of database '{$dbname}' is not a regular file: " . basename($dataPath));
            }
            $old = $this->checkpointOnDisk($path);
            $index = $this->rebuildSegmentIndexFromData($dbname, $shardId, $old);
            if ($shardId !== null) {
                $this->shardMeta->recountMeta($dbname);
            }



            if ($secondaries) {
                $this->rebuildSecondaryIndexes($dbname, [$shardId]);
            }
            return $index;
        }, 'rebuildIndex');
    }





    private function checkpointOnDisk($path)
    {
        $checkpoint = KeyIndex::readFile($path);
        if ($checkpoint === null) {
            return null;
        }
        $this->cache->noteIndexRead(KeyIndex::HEADER + strlen($checkpoint[1]));
        return KeyIndex::fromFile($checkpoint[0], $checkpoint[1]);
    }





    public function rebuildSecondaryIndexes($dbname, array $segments)
    {
        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        if (empty($manifest['fields']) && empty($manifest['spatial'])) {
            return;
        }
        $known = $this->segments->listSegments($dbname);


        $guard = function (callable $build, $what, array $files) use ($dbname) {
            try {
                $build();
            } catch (\Throwable $e) {
                if ($e->getCode() === \noneDB::LOCK_FAILED) {
                    throw $e;
                }
                foreach ($files as $file) {
                    $this->io->fsUnlink($file);
                    unset($this->fieldIndexCache[$file], $this->spatialIndexCache[$file]);
                }
                $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'index-dropped', 'index' => $what, 'error' => $e->getMessage()]);
            }
        };
        foreach ($segments as $shardId) {
            if (!in_array($shardId, $known, true)) {
                continue;
            }
            foreach ($manifest['fields'] as $field) {
                $guard(function () use ($dbname, $field, $shardId) {
                    $index = $this->fieldIndex->buildSegmentFieldIndex($dbname, $shardId, $field);
                    $this->fieldIndex->writeFieldIndex($dbname, $field, $index, $shardId);
                }, 'field ' . $field, [$this->fieldIndex->getFieldIndexPath($dbname, $field, $shardId)]);
            }
            foreach ($manifest['spatial'] as $field) {
                $guard(function () use ($dbname, $field, $shardId, $manifest) {
                    $tree = $this->rtree->buildSegmentSpatialIndex(
                        $dbname,
                        $field,
                        $shardId,
                        isset($manifest['spatialOptions'][$field]['nodeSize']) ? ['nodeSize' => $manifest['spatialOptions'][$field]['nodeSize']] : []
                    );
                    $this->rtree->writeSpatialIndex($dbname, $field, $tree, $shardId);
                    if ($shardId !== null) {
                        $this->rtree->updateGlobalSpatialShard($dbname, $field, $shardId, $tree);
                    }
                }, 'spatial ' . $field, [$this->rtree->getSpatialIndexPath($dbname, $field, $shardId)]);
            }
            $this->cache->evictBetweenSegments();
        }
        if ($this->segments->isSharded($dbname)) {
            foreach ($manifest['fields'] as $field) {
                $guard(function () use ($dbname, $field) {
                    $this->globalFieldIndex->rebuildGlobalFieldIndex($dbname, $field);
                }, 'global field ' . $field, [$this->globalFieldIndex->getGlobalFieldIndexPath($dbname, $field)]);
            }
        }
    }










    public function writableSegmentIndex($dbname, $shardId)
    {
        $path = $this->getJsonlIndexPath($dbname, $shardId);
        $index = $this->readJsonlIndex($dbname, $shardId, $path);
        if ($index === null) {
            return null;
        }
        if (!isset($this->writableIndexes[$path])) {
            $dataPath = $this->segments->segDataPath($dbname, $shardId);
            clearstatcache(true, $dataPath);
            $size = (int)@filesize($dataPath);
            if ($size < (int)$index['s']) {
                $index = $this->repairSegmentIndex($dbname, $shardId);
                clearstatcache(true, $dataPath);
                $size = (int)@filesize($dataPath);
            }
            if ($size > (int)$index['s']) {
                $this->recovery->quarantineAndCut($dbname, $shardId, $dataPath, (int)$index['s'], $size);
            }
            $this->writableIndexes[$path] = true;
        }
        unset($this->indexCache[$path]);
        return $index;
    }




    public function releaseSegmentIndex($dbname, $shardId, array $index)
    {
        $path = $this->getJsonlIndexPath($dbname, $shardId);
        $this->indexCache[$path] = $index;
        $this->verifiedIndexes[$path] = true;
    }







    public function rebuildSegmentIndexFromData($dbname, $shardId, $old = null)
    {
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        if ($old === null) {
            $old = $this->checkpointOnDisk(self::ckptPath($dataPath));
        }
        $index = $this->newJsonlIndex();
        if ($old !== null) {
            $index['created'] = $old['created'] ?? $index['created'];
            if ($shardId === null && isset($old['n'])) {
                $index['n'] = (int)$old['n'];
            }
        }
        clearstatcache(true, $dataPath);
        $this->replaySegment($dbname, $shardId, $index, (int)@filesize($dataPath), $old);
        $this->locks->bumpEpoch($dbname);
        $index['e'] = bin2hex(random_bytes(4));
        $path = self::ckptPath($dataPath);
        $this->indexCache[$path] = $index;
        $this->verifiedIndexes[$path] = true;
        $this->writeCheckpoint($dbname, $shardId, $index);
        return $this->indexCache[$path];
    }





    public function classifyLine($json, $base, $limit)
    {
        $record = json_decode($json, true);
        if (!is_array($record)) {
            return null;
        }
        if (count($record) === 1 && isset($record['__nonedb_deleted']) && is_int($record['__nonedb_deleted'])) {
            $key = $record['__nonedb_deleted'];
            return $key >= $base && ($limit === null || $key < $limit) ? ['t', $key] : null;
        }
        if (isset($record['key']) && is_int($record['key'])) {
            $key = $record['key'];
            return $key >= $base && ($limit === null || $key < $limit) ? ['r', $key, 0, strlen($json)] : null;
        }
        return null;
    }








    public function salvageLine($json, $lineOffset, array $oldEnds, $base, $limit)
    {
        $end = $lineOffset + strlen($json);
        if (isset($oldEnds[$end]) && $oldEnds[$end][1] > $lineOffset) {
            $start = $oldEnds[$end][1] - $lineOffset;
            $entry = $this->classifySalvaged(substr($json, $start), $base, $limit);
            if ($entry !== null && $entry[0] === 'r' && $entry[1] === $oldEnds[$end][0]) {
                return ['r', $entry[1], $start, strlen($json) - $start];
            }
        }
        $pos = strlen($json);
        for ($tries = 0; $tries < 4096; $tries++) {
            $pos = $pos > 0 ? strrpos($json, '{', $pos - strlen($json) - 1) : false;
            if ($pos === false || $pos === 0) {
                return null;
            }
            $entry = $this->classifySalvaged(substr($json, $pos), $base, $limit);
            if ($entry !== null) {
                return $entry[0] === 't' ? $entry : ['r', $entry[1], $pos, strlen($json) - $pos];
            }
        }
        return null;
    }




    private function classifySalvaged($candidate, $base, $limit)
    {
        $entry = $this->classifyLine($candidate, $base, $limit);
        if ($entry === null || $entry[0] === 't') {
            return $entry;
        }
        $record = json_decode($candidate, true);
        $keys = array_keys($record);
        return end($keys) === 'key' && $keys !== range(0, count($keys) - 1) ? $entry : null;
    }
















    private const DECODE_MAX_KEYS = 250000;

    private const DECODE_AT_FIRST_USE = 65536;

    private const DECODED_KEY_BYTES = 80;




    private const KEYS_PER_LOOKUP = 8;










    private function decodeKeyIndex($path)
    {
        $live = $this->indexCache[$path]['live'];
        if ($live <= self::DECODE_MAX_KEYS && \noneDB\Internal\Cache\CacheManager::decodeFits(self::DECODED_KEY_BYTES * $live)) {
            $this->indexCache[$path] = KeyIndex::materialize($this->indexCache[$path]);
            $this->cacheGrew = true;
        }
    }






    public function decodeDueIndexes($lockPath)
    {
        foreach ($this->decodeDue[$lockPath] as $path => $unused) {
            if (isset($this->indexCache[$path], $this->verifiedIndexes[$path]) && $this->indexCache[$path]['kb'] !== '') {
                $this->decodeKeyIndex($path);
            }
        }
        unset($this->decodeDue[$lockPath]);
    }





    public function decodedIndex($dbname, $shardId)
    {
        $index = $this->readJsonlIndex($dbname, $shardId);
        if ($index === null || $index['kb'] === '') {
            return $index;
        }
        $path = self::ckptPath($this->segments->segDataPath($dbname, $shardId));
        $this->decodeKeyIndex($path);
        return $this->indexCache[$path] ?? $index;
    }


    public function noteLookups($dataPath, $n)
    {
        $path = self::ckptPath($dataPath);
        if (!isset($this->indexCache[$path]) || $this->indexCache[$path]['kb'] === '') {
            return;
        }
        $this->indexCache[$path]['looked'] += $n;
        if (($this->indexCache[$path]['uses'] + $this->indexCache[$path]['looked']) * self::KEYS_PER_LOOKUP >= $this->indexCache[$path]['live']) {
            $this->decodeKeyIndex($path);
        }
    }
    public const CHECKPOINT_LINES = 64;
    public const CHECKPOINT_BYTES = 1048576;





    private const UNDO_PAST_CUT_BYTES = 65536;
}
}
namespace noneDB\Internal\Storage {

use function array_combine, array_fill, array_filter, array_intersect_key, array_key_last, array_keys,
array_replace, array_slice, array_values, count, crc32, in_array, intdiv, is_array, is_int, is_string,
fclose, fopen, fread, fseek, fstat, json_decode, json_encode, ksort, max, min, pack, range, rtrim, str_pad, strlen, strrpos, substr, time, unpack;

use const JSON_UNESCAPED_SLASHES, PHP_INT_MAX, PHP_INT_MIN;











final class KeyIndex
{
    public const HEADER = 512;
    public const BLOCK = 4096;
    public const DENSE_SLOTS = 341;
    public const SPARSE_ENTRIES = 255;

    public const CRC_RESIDUE = 0x2144DF1C;


    public static function emptyIndex(): array
    {
        $now = time();
        return ['n' => 0, 'd' => 0, 't' => 0, 's' => 0, 'e' => null, 'created' => $now, 'updated' => $now,
            'ck' => -1, 'ckh' => null, 'tl' => 0, 'kb' => '', 'kl' => 'dense', 'kbase' => 0, 'kslots' => 0, 'kmax' => -1, 'live' => 0,
            'p' => [], 'l' => [], 'x' => [], 'looked' => 0, 'uses' => 0, 'ses' => -1];
    }




    public static function baseGet(array $index, int $key): ?array
    {
        $kb = $index['kb'];
        if ($kb === '') {
            return null;
        }
        $local = $key - $index['kbase'];
        if ($local < 0) {
            return null;
        }
        $slots = $index['kslots'];
        if ($index['kl'] === 'dense') {
            if ($local >= $slots) {
                return null;
            }
            $block = intdiv($local, self::DENSE_SLOTS);
            $first = $block * self::DENSE_SLOTS;
            $m = $slots - $first < self::DENSE_SLOTS ? $slots - $first : self::DENSE_SLOTS;
            $at = $block * self::BLOCK;
            $length = unpack('V', $kb, $at + 8 * $m + 4 * ($local - $first))[1];
            return $length === 0 ? null : [unpack('P', $kb, $at + 8 * ($local - $first))[1], $length];
        }
        $lo = 0;
        $hi = $slots - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            $block = intdiv($mid, self::SPARSE_ENTRIES);
            $first = $block * self::SPARSE_ENTRIES;
            $i = $mid - $first;
            $at = $block * self::BLOCK;
            $found = unpack('V', $kb, $at + 4 * $i)[1];
            if ($found === $local) {
                $m = $slots - $first < self::SPARSE_ENTRIES ? $slots - $first : self::SPARSE_ENTRIES;
                return [unpack('P', $kb, $at + 4 * $m + 8 * $i)[1], unpack('V', $kb, $at + 12 * $m + 4 * $i)[1]];
            }
            if ($found < $local) {
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        return null;
    }

    public static function has(array $index, int $key): bool
    {
        return isset($index['p'][$key]) || ($index['kb'] !== '' && !isset($index['x'][$key]) && self::baseGet($index, $key) !== null);
    }

    public static function count(array $index): int
    {
        return $index['live'];
    }




    public static function set(array &$index, int $key, int $offset, int $length): bool
    {
        $existed = isset($index['p'][$key]) || (!isset($index['x'][$key]) && self::baseGet($index, $key) !== null);
        $index['p'][$key] = $offset;
        $index['l'][$key] = $length;
        unset($index['x'][$key]);
        if (!$existed) {
            $index['live']++;
        }
        return $existed;
    }





    public static function setLines(array &$index, array $lines, int $offset): int
    {
        $replaced = 0;
        $added = 0;
        $p = &$index['p'];
        $l = &$index['l'];
        if ($index['kb'] === '') {
            foreach ($lines as $key => $json) {
                if (isset($p[$key])) {
                    $replaced++;
                } else {
                    $added++;
                }
                $p[$key] = $offset;
                $l[$key] = $length = strlen($json);
                $offset += $length + 1;
            }
        } else {
            $x = &$index['x'];
            foreach ($lines as $key => $json) {
                if (isset($p[$key]) || (!isset($x[$key]) && self::baseGet($index, $key) !== null)) {
                    $replaced++;
                } else {
                    $added++;
                }
                $p[$key] = $offset;
                $l[$key] = $length = strlen($json);
                unset($x[$key]);
                $offset += $length + 1;
            }
            unset($x);
        }
        unset($p, $l);
        $index['live'] += $added;
        return $replaced;
    }


    public static function removeMany(array &$index, array $keys): int
    {
        $removed = 0;
        if ($index['kb'] === '') {

            $p = &$index['p'];
            $l = &$index['l'];
            foreach ($keys as $key) {
                if (isset($p[$key])) {
                    unset($p[$key], $l[$key]);
                    $removed++;
                }
            }
            unset($p, $l);
            $index['live'] -= $removed;
            return $removed;
        }
        foreach ($keys as $key) {
            if (self::remove($index, (int)$key)) {
                $removed++;
            }
        }
        return $removed;
    }


    public static function remove(array &$index, int $key): bool
    {
        if (isset($index['p'][$key])) {
            unset($index['p'][$key], $index['l'][$key]);
            if (self::baseGet($index, $key) !== null) {
                $index['x'][$key] = true;
            }
            $index['live']--;
            return true;
        }
        if (isset($index['x'][$key]) || self::baseGet($index, $key) === null) {
            return false;
        }
        $index['x'][$key] = true;
        $index['live']--;
        return true;
    }


    public static function maxKey(array $index): int
    {
        $max = $index['kmax'] >= 0 && !isset($index['x'][$index['kmax']]) ? $index['kmax'] : self::bodyMax($index);
        foreach ($index['p'] as $key => $unused) {
            if ($key > $max) {
                $max = $key;
            }
        }
        return $max;
    }



    public static function keys(array $index): array
    {
        if ($index['kb'] === '') {
            return array_keys($index['p']);
        }
        if (empty($index['p']) && empty($index['x'])) {
            return self::baseKeys($index);
        }

        $live = self::bodyArrays($index)[1];
        foreach ($index['x'] as $key => $unused) {
            unset($live[$key]);
        }
        if (!empty($index['l'])) {
            foreach ($index['l'] as $key => $length) {
                $live[$key] = $length;
            }
            ksort($live);
        }
        return array_keys($live);
    }




    public static function locate(array $index, ?array $keys): array
    {
        $positions = [];
        $lengths = [];
        if ($keys === null) {


            $all = self::materialize($index);
            return [$all['p'], $all['l']];
        }
        $p = $index['p'];
        $l = $index['l'];
        $x = $index['x'];
        foreach ($keys as $key) {
            if (isset($p[$key])) {
                $positions[$key] = $p[$key];
                $lengths[$key] = $l[$key];
            } elseif (!isset($x[$key]) && ($e = self::baseGet($index, (int)$key)) !== null) {
                $positions[$key] = $e[0];
                $lengths[$key] = $e[1];
            }
        }
        return [$positions, $lengths];
    }





    public static function materialize(array $index): array
    {
        if ($index['kb'] === '') {
            return $index;
        }
        [$p, $l] = self::bodyArrays($index);
        foreach ($index['x'] as $key => $unused) {
            unset($p[$key], $l[$key]);
        }
        foreach ($index['p'] as $key => $offset) {
            $p[$key] = $offset;
            $l[$key] = $index['l'][$key];
        }
        $index['p'] = $p;
        $index['l'] = $l;
        $index['x'] = [];
        $index['kb'] = '';
        $index['kslots'] = 0;
        $index['kmax'] = -1;
        return $index;
    }


    private static function bodyArrays(array $index): array
    {
        $kb = $index['kb'];
        $base = $index['kbase'];
        $slots = $index['kslots'];
        $p = [];
        $l = [];
        if ($index['kl'] === 'dense') {
            if ($slots === 0) {
                return [[], []];
            }

            $offsets = '';
            $lengths = '';
            for ($block = 0, $first = 0; $first < $slots; $block++, $first += self::DENSE_SLOTS) {
                $m = min(self::DENSE_SLOTS, $slots - $first);
                $at = $block * self::BLOCK;
                $offsets .= substr($kb, $at, 8 * $m);
                $lengths .= substr($kb, $at + 8 * $m, 4 * $m);
            }

            $keys = range($base, $base + $slots - 1);
            $l = array_combine($keys, unpack('V*', $lengths));
            $lengths = null;
            if (in_array(0, $l, true)) {
                $l = array_filter($l);
            }
            $p = array_combine($keys, unpack('P*', $offsets));
            $offsets = $keys = null;
            if (count($l) < $slots) {
                $p = array_intersect_key($p, $l);
            }
            return [$p, $l];
        }
        for ($block = 0, $first = 0; $first < $slots; $block++, $first += self::SPARSE_ENTRIES) {
            $m = min(self::SPARSE_ENTRIES, $slots - $first);
            $at = $block * self::BLOCK;
            $keys = [];
            foreach (unpack('V' . $m, $kb, $at) as $local) {
                $keys[] = $base + $local;
            }
            $p += array_combine($keys, unpack('P' . $m, $kb, $at + 4 * $m));
            $l += array_combine($keys, unpack('V' . $m, $kb, $at + 12 * $m));
        }
        return [$p, $l];
    }







    private static function baseKeys(array $index): array
    {
        return array_keys(self::bodyArrays($index)[1]);
    }





    public static function encodeBody(array $index, int $base): array
    {
        [$p, $l] = self::allArrays($index);
        $live = count($p);
        $max = $live === 0 ? -1 : (int)array_key_last($p);
        $slots = $max < $base ? 0 : $max - $base + 1;
        $body = '';
        if ($slots <= max(1024, 4 * $live)) {

            $zeros = $slots === 0 ? [] : array_fill($base, $slots, 0);
            $offsets = array_values($live === $slots ? $p : array_replace($zeros, $p));
            $lengths = array_values($live === $slots ? $l : array_replace($zeros, $l));
            unset($zeros);
            for ($first = 0; $first < $slots; $first += self::DENSE_SLOTS) {
                $m = min(self::DENSE_SLOTS, $slots - $first);
                $data = pack('P*', ...array_slice($offsets, $first, $m)) . pack('V*', ...array_slice($lengths, $first, $m));
                $body .= $data . pack('V', crc32($data));
            }
            return ['dense', $slots, $body, $max, $live];
        }
        $keys = [];
        $offsets = [];
        $lengths = [];
        foreach ($p as $key => $offset) {
            $keys[] = $key - $base;
            $offsets[] = $offset;
            $lengths[] = $l[$key];
            if (count($keys) === self::SPARSE_ENTRIES) {
                $data = str_pad(pack('V*', ...$keys) . pack('P*', ...$offsets) . pack('V*', ...$lengths), self::BLOCK - 4, "\0");
                $body .= $data . pack('V', crc32($data));
                $keys = [];
                $offsets = [];
                $lengths = [];
            }
        }
        if (!empty($keys)) {
            $data = str_pad(pack('V*', ...$keys) . pack('P*', ...$offsets) . pack('V*', ...$lengths), self::BLOCK - 4, "\0");
            $body .= $data . pack('V', crc32($data));
        }
        return ['sparse', $live, $body, $max, $live];
    }


    private static function allArrays(array $index): array
    {
        if ($index['kb'] === '') {
            $p = $index['p'];
            $l = $index['l'];
        } else {
            [$p, $l] = self::bodyArrays($index);
            foreach ($index['x'] as $key => $unused) {
                unset($p[$key], $l[$key]);
            }
            foreach ($index['p'] as $key => $offset) {
                $p[$key] = $offset;
                $l[$key] = $index['l'][$key];
            }
        }

        $previous = PHP_INT_MIN;
        foreach ($p as $key => $unused) {
            if ($key < $previous) {
                ksort($p);
                ksort($l);
                break;
            }
            $previous = $key;
        }
        return [$p, $l];
    }


    public static function sealHeader(string $json): string
    {
        return substr($json, 0, -1) . ',"crc":' . crc32($json) . '}';
    }


    public static function openHeader(string $line): ?array
    {
        $line = rtrim($line, " \n");
        $at = strrpos($line, ',"crc":');
        if ($at === false || substr($line, $at + 7, -1) !== (string)crc32(substr($line, 0, $at) . '}')) {
            return null;
        }
        $header = json_decode($line, true);
        if (!is_array($header)) {
            return null;
        }
        unset($header['crc']);
        return $header;
    }


    public static function encodeFile(array $header, string $body): string
    {
        return str_pad(self::sealHeader((string)json_encode($header, JSON_UNESCAPED_SLASHES)), self::HEADER - 1, ' ') . "\n" . $body;
    }





    public static function decodeFile($raw): ?array
    {
        if (!is_string($raw) || strlen($raw) < self::HEADER) {
            return null;
        }
        $header = self::headerOf(substr($raw, 0, self::HEADER));
        if ($header === null || strlen($raw) !== self::HEADER + self::bodyLength($header)) {
            return null;
        }
        $body = substr($raw, self::HEADER);
        return self::bodyFits($body) ? [$header, $body] : null;
    }





    public static function readFile(string $path): ?array
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return null;
        }
        try {
            $header = self::headerOf((string)fread($fp, self::HEADER));
            if ($header === null) {
                return null;
            }
            $length = self::bodyLength($header);
            if ((fstat($fp)['size'] ?? null) !== self::HEADER + $length) {
                return null;
            }
            $body = $length === 0 ? '' : (string)fread($fp, $length);
            if (strlen($body) !== $length) {
                return null;
            }
            return self::bodyFits($body) ? [$header, $body] : null;
        } finally {
            fclose($fp);
        }
    }






    public static function entriesAt(string $path, array $header, array $keys): ?array
    {
        $fp = $header['layout'] === 'dense' ? @fopen($path, 'rb') : false;
        if ($fp === false) {
            return null;
        }
        try {
            $found = [];
            $blocks = [];
            foreach ($keys as $key) {
                $local = $key - $header['base'];
                if ($local < 0 || $local >= $header['slots']) {
                    continue;
                }
                $block = intdiv($local, self::DENSE_SLOTS);
                if (!isset($blocks[$block])) {
                    fseek($fp, self::HEADER + $block * self::BLOCK);
                    $blocks[$block] = (string)fread($fp, self::BLOCK);
                    if (crc32($blocks[$block]) !== self::CRC_RESIDUE) {
                        return null;
                    }
                }

                $entry = self::baseGet(['kb' => $blocks[$block], 'kl' => 'dense', 'kbase' => $header['base'] + $block * self::DENSE_SLOTS,
                    'kslots' => min(self::DENSE_SLOTS, $header['slots'] - $block * self::DENSE_SLOTS)], $key);
                if ($entry !== null) {
                    $found[$key] = $entry;
                }
            }
            return $found;
        } finally {
            fclose($fp);
        }
    }


    public static function readHeader(string $path): ?array
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return null;
        }
        $head = (string)fread($fp, self::HEADER);
        fclose($fp);
        return self::headerOf($head);
    }


    private static function headerOf(string $head): ?array
    {
        if (strlen($head) !== self::HEADER || $head[self::HEADER - 1] !== "\n") {
            return null;
        }
        $header = self::openHeader(substr($head, 0, self::HEADER - 1));
        if ($header === null || ($header['kind'] ?? null) !== 'kix' || ($header['v'] ?? null) !== 1
            || !in_array($header['layout'] ?? null, ['dense', 'sparse'], true)) {
            return null;
        }
        foreach (['base', 'slots', 'live', 'n', 'd', 't', 's'] as $member) {
            if (!is_int($header[$member] ?? null) || $header[$member] < 0) {
                return null;
            }
        }

        return $header['slots'] > intdiv(PHP_INT_MAX, self::BLOCK) || $header['base'] > PHP_INT_MAX - $header['slots'] - 0xFFFFFFFF ? null : $header;
    }


    private static function bodyLength(array $header): int
    {
        $dense = $header['layout'] === 'dense';
        $per = $dense ? self::DENSE_SLOTS : self::SPARSE_ENTRIES;
        $slots = $header['slots'];
        $blocks = $slots === 0 ? 0 : intdiv($slots - 1, $per) + 1;
        return $blocks === 0 ? 0 : ($blocks - 1) * self::BLOCK + ($dense ? ($slots - ($blocks - 1) * $per) * 12 + 4 : self::BLOCK);
    }


    private static function bodyFits(string $body): bool
    {
        for ($at = 0, $length = strlen($body); $at < $length; $at += self::BLOCK) {
            if (crc32(substr($body, $at, self::BLOCK)) !== self::CRC_RESIDUE) {
                return false;
            }
        }
        return true;
    }




    public static function fromFile(array $header, string $body): array
    {
        $index = self::emptyIndex();
        foreach (['n', 'd', 't', 's', 'created', 'updated', 'z', 'sid'] as $member) {
            if (isset($header[$member])) {
                $index[$member] = $header[$member];
            }
        }
        $index['e'] = isset($header['e']) && is_string($header['e']) ? $header['e'] : null;
        $index['kb'] = $body;
        $index['kl'] = $header['layout'];
        $index['kbase'] = $header['base'];
        $index['kslots'] = $header['slots'];
        $index['live'] = $header['live'];
        $index['kmax'] = self::bodyMax($index);
        $index['ck'] = $header['s'];
        return $index;
    }





    private static function bodyMax(array $index): int
    {
        if ($index['kl'] === 'sparse') {
            for ($i = $index['kslots'] - 1; $i >= 0; $i--) {
                $block = intdiv($i, self::SPARSE_ENTRIES);
                $key = $index['kbase'] + unpack('V', $index['kb'], $block * self::BLOCK + 4 * ($i - $block * self::SPARSE_ENTRIES))[1];
                if (!isset($index['x'][$key])) {
                    return $key;
                }
            }
            return -1;
        }
        for ($local = $index['kslots'] - 1; $local >= 0; $local--) {
            $key = $index['kbase'] + $local;
            if (!isset($index['x'][$key]) && self::baseGet($index, $key) !== null) {
                return $key;
            }
        }
        return -1;
    }




    public static function rebased(array $index, string $layout, int $slots, string $body, int $max, int $base): array
    {
        $index['kb'] = $body;
        $index['kl'] = $layout;
        $index['kbase'] = $base;
        $index['kslots'] = $slots;
        $index['kmax'] = $max;
        $index['p'] = [];
        $index['l'] = [];
        $index['x'] = [];
        return $index;
    }
}
}
namespace noneDB\Internal\Storage {

use function bin2hex, clearstatcache, count, ctype_digit, dirname, file_get_contents, in_array, is_array, is_dir,
is_file, is_int, is_link, is_string, max, preg_match, random_bytes, rtrim, scandir, sort, strlen, substr, time;

use const LOCK_EX;




final class Layout
{

    private $k;

    private $rt;

    private $currentGenerations;
    private $dbDir;
    private $dbHomes;
    private $durable;
    private $formatRecords;
    private $genPaths;
    private $lockPaths;
    private $shardSize;
    private $lockRegistry;
    private $noWrites;
    private $staticCacheEnabled;
    private $staticSanitizeCache;
    private $cache;
    private $io;
    private $locks;
    private $recovery;
    private $recoveryLog;
    private $store;
    private $sync;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->io, $this->locks, $this->recovery, $this->recoveryLog, $this->store, $this->sync, $this->txnJournal);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->currentGenerations = &$k->currentGenerations;
        $this->dbDir = &$k->dbDir;
        $this->dbHomes = &$k->dbHomes;
        $this->durable = &$k->durable;
        $this->formatRecords = &$k->formatRecords;
        $this->genPaths = &$k->genPaths;
        $this->lockPaths = &$k->lockPaths;
        $this->shardSize = &$k->shardSize;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->noWrites = &$rt->noWrites;
        $this->staticCacheEnabled = &$rt->staticCacheEnabled;
        $this->staticSanitizeCache = &$rt->staticSanitizeCache;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->io = null;
        $this->locks = null;
        $this->recovery = null;
        $this->recoveryLog = null;
        $this->store = null;
        $this->sync = null;
        $this->txnJournal = null;
        $this->k = null;
        $this->rt = null;
    }











    public function normalizeDbName($dbname)
    {
        if (is_int($dbname)) {
            $dbname = (string)$dbname;
        }
        if (!is_string($dbname)) {
            throw new \InvalidArgumentException('noneDB: database name must be a string');
        }
        if (isset($this->staticSanitizeCache[$dbname])) {
            return $dbname;
        }
        if ($dbname === '' || preg_match("/^[A-Za-z0-9' -]+$/D", $dbname) !== 1) {
            throw new \InvalidArgumentException(
                "noneDB: invalid database name '{$dbname}'. Only letters A-Z/a-z, digits, space, apostrophe (') and hyphen (-) are allowed."
            );
        }
        if ($this->staticCacheEnabled) {
            if (count($this->staticSanitizeCache) >= StoreRecord::NAMES_KEPT) {
                $this->staticSanitizeCache = [];
            }
            $this->staticSanitizeCache[$dbname] = true;
        }
        return $dbname;
    }

    public function dbHome($dbname)
    {
        if (isset($this->dbHomes[$dbname])) {
            return $this->dbHomes[$dbname];
        }
        if (count($this->dbHomes) >= StoreRecord::NAMES_KEPT) {
            $this->dbHomes = $this->lockPaths = [];
        }
        $home = $this->dbHomes[$dbname] = $this->dbDir . $this->store->locator($dbname) . '.ndb4/';
        $this->lockPaths[$dbname] = $home . 'LOCK';
        return $home;
    }





    public function generationNumber($dbname)
    {
        $lock = $this->locks->getLockPath($dbname);
        if (isset($this->currentGenerations[$lock])) {
            return $this->currentGenerations[$lock];
        }
        $format = $this->readFormatRecord($dbname);
        $current = $format === null ? null : $this->readCurrentRecord($dbname, $format);
        $generation = $current === null ? 1 : $current['generation'];
        if ($current !== null) {
            $this->currentGenerations[$lock] = $generation;
        }
        return $generation;
    }

    public function genDir($dbname)
    {
        $home = $this->dbHomes[$dbname] ?? $this->dbHome($dbname);
        $generation = $this->currentGenerations[$this->lockPaths[$dbname]] ?? $this->generationNumber($dbname);
        if (($this->genPaths[$dbname]['gen'] ?? null) !== $generation) {


            if (count($this->genPaths) >= StoreRecord::NAMES_KEPT) {
                $this->genPaths = [];
            }
            $this->genPaths[$dbname] = ['gen' => $generation, 'dir' => $home . 'generations/' . $generation . '/'];
        }
        return $this->genPaths[$dbname]['dir'];
    }




    public function genPath($dbname, $relative)
    {

        $paths = $this->genPaths[$dbname] ?? null;
        if (isset($paths['f'][$relative]) && $paths['gen'] === ($this->currentGenerations[$this->lockPaths[$dbname]] ?? null)) {
            return $paths['f'][$relative];
        }
        $dir = $this->genDir($dbname);
        return $this->genPaths[$dbname]['f'][$relative] ?? ($this->genPaths[$dbname]['f'][$relative] = $dir . $relative);
    }

    public static function segmentName($shardId)
    {
        return $shardId === null ? 'main' : 's' . $shardId;
    }




    public function readFormatRecord($dbname)
    {
        $lock = $this->lockPaths[$dbname] ?? $this->locks->getLockPath($dbname);
        if (isset($this->formatRecords[$lock])) {
            return $this->formatRecords[$lock];
        }
        $record = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($this->dbHome($dbname) . 'FORMAT'), 'database');
        if ($record !== null && !$this->validIdentity($record, $dbname)) {
            $record = null;
        }
        if ($record !== null) {
            $this->formatRecords[$lock] = $record;
        }
        return $record;
    }




    public function validIdentity(array $record, $dbname)
    {
        return ($record['storageFormat'] ?? null) === \noneDB::STORAGE_FORMAT && is_string($record['databaseId'] ?? null)
            && ($record['name'] ?? null) === (string)$dbname && is_int($record['shardSize'] ?? null) && $record['shardSize'] > 0
            && is_int($record['createdAt'] ?? null);
    }




    private function readCurrentRecord($dbname, array $format)
    {
        $record = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($this->dbHome($dbname) . 'CURRENT'), 'current');
        if ($record === null || ($record['databaseId'] ?? null) !== $format['databaseId'] || !is_int($record['generation'] ?? null)
            || $record['generation'] < 1) {
            return null;
        }
        return $this->readGenerationMetadata($dbname, $record['generation'], $format['databaseId']) === null ? null : $record;
    }

    private function readGenerationMetadata($dbname, $generation, $databaseId)
    {
        $record = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($this->dbHome($dbname) . 'generations/' . $generation . '/metadata'), 'generation');
        if ($record === null || ($record['databaseId'] ?? null) !== $databaseId || ($record['generation'] ?? null) !== $generation
            || !$this->validIdentity($record, $dbname) || !in_array($record['layout'] ?? null, ['single', 'sharded'], true)) {
            return null;
        }
        return $record;
    }

    public function identityOf(array $record)
    {
        return ['storageFormat' => $record['storageFormat'], 'databaseId' => $record['databaseId'], 'name' => $record['name'],
            'shardSize' => $record['shardSize'], 'createdAt' => $record['createdAt'],
            'formatOptions' => (object)(is_array($record['formatOptions'] ?? null) ? $record['formatOptions'] : [])];
    }

    public function writeGenerationMetadata($dbname, $generation, array $identity, $layout)
    {
        $record = ['magic' => 'NONEDB4', 'kind' => 'generation'] + $identity + ['generation' => $generation, 'layout' => $layout];
        if (!$this->io->writeFileAtomic($this->dbHome($dbname) . 'generations/' . $generation . '/metadata', \noneDB\Internal\Storage\StoreRecord::sealRecord($record), 'durable')) {
            throw new \RuntimeException("noneDB: cannot write the metadata of generation {$generation} of database '{$dbname}'");
        }
    }

    private function writeCurrentRecord($dbname, $databaseId, $generation)
    {
        $record = ['magic' => 'NONEDB4', 'kind' => 'current', 'databaseId' => $databaseId, 'generation' => $generation];
        if (!$this->io->writeFileAtomic($this->dbHome($dbname) . 'CURRENT', \noneDB\Internal\Storage\StoreRecord::sealRecord($record), 'durable')) {
            throw new \RuntimeException("noneDB: cannot write CURRENT of database '{$dbname}'");
        }
        $this->currentGenerations[$this->locks->getLockPath($dbname)] = $generation;
    }

    private function writeFormatRecord($dbname, array $identity)
    {
        $record = ['magic' => 'NONEDB4', 'kind' => 'database'] + $identity;
        if (!$this->io->writeFileAtomic($this->dbHome($dbname) . 'FORMAT', \noneDB\Internal\Storage\StoreRecord::sealRecord($record), 'durable')) {
            throw new \RuntimeException("noneDB: cannot write FORMAT of database '{$dbname}'");
        }
        $this->formatRecords[$this->locks->getLockPath($dbname)] = \noneDB\Internal\Storage\StoreRecord::openRecord(\noneDB\Internal\Storage\StoreRecord::sealRecord($record), 'database');
    }




    public function dbPresent($dbname)
    {
        return $this->readFormatRecord($dbname) !== null;
    }





    private function dbHomeEntries($dbname)
    {
        $entries = [];
        foreach (@scandir($this->dbHome($dbname)) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && $entry !== 'LOCK' && preg_match('/\.tmp[0-9a-f]{8}$/', $entry) !== 1) {
                $entries[] = $entry;
            }
        }
        return $entries;
    }






    public function resolveDatabaseState($dbname, $path)
    {
        $flags = $this->lockRegistry[$path]['flags'];
        $format = $this->readFormatRecord($dbname);
        if (!empty($flags['d'])) {
            $this->requireExclusiveRecovery($dbname, $path, function () use ($dbname, $path) {
                $this->dropDatabaseFiles($dbname, $path);
            });
            return;
        }
        if (!empty($flags['c'])) {
            $this->requireExclusiveRecovery($dbname, $path, function () use ($dbname, $path) {
                if ($this->readFormatRecord($dbname) === null) {
                    $this->undoCreation($dbname, $path);
                    return;
                }
                unset($this->lockRegistry[$path]['flags']['c']);
                $this->locks->saveLockState($path);
            });
            return;
        }
        if ($format !== null) {
            if (isset($this->currentGenerations[$path])) {
                return;
            }
            $current = $this->readCurrentRecord($dbname, $format);
            if ($current === null) {
                $this->forgetDatabaseLayout($dbname);
                throw new \RuntimeException("noneDB: database '{$dbname}' is damaged: CURRENT is missing or invalid", \noneDB::FORMAT_DAMAGED);
            }
            $this->currentGenerations[$path] = $current['generation'];
            return;
        }
        if (empty($this->dbHomeEntries($dbname))) {
            return;
        }

        if ($this->noWrites > 0) {
            throw new \RuntimeException("noneDB: database '{$dbname}' is damaged: FORMAT is missing or invalid", \noneDB::FORMAT_DAMAGED);
        }
        $this->requireExclusiveRecovery($dbname, $path, function () use ($dbname) {
            if ($this->readFormatRecord($dbname) !== null) {
                return;
            }
            $current = \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($this->dbHome($dbname) . 'CURRENT'), 'current');
            $metadata = $current === null || !is_int($current['generation'] ?? null) ? null
                : \noneDB\Internal\Storage\StoreRecord::openRecord(@file_get_contents($this->dbHome($dbname) . 'generations/' . $current['generation'] . '/metadata'), 'generation');
            if ($metadata === null || ($metadata['databaseId'] ?? null) !== ($current['databaseId'] ?? false)
                || ($metadata['generation'] ?? null) !== $current['generation'] || !$this->validIdentity($metadata, $dbname)) {
                throw new \RuntimeException("noneDB: database '{$dbname}' is damaged: FORMAT is missing or invalid and cannot be repaired with proof", \noneDB::FORMAT_DAMAGED);
            }
            $this->writeFormatRecord($dbname, $this->identityOf($metadata));
            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'format-repaired', 'generation' => $current['generation']]);
        });
    }




    private function requireExclusiveRecovery($dbname, $path, callable $fn)
    {
        if ($this->noWrites > 0) {
            return;
        }
        if ($this->lockRegistry[$path]['mode'] === LOCK_EX) {
            $fn();
            return;
        }
        $this->locks->withLock($dbname, true, $fn, 'recovery');
    }




    public function forgetDatabaseLayout($dbname)
    {
        $lock = $this->locks->getLockPath($dbname);
        unset($this->currentGenerations[$lock], $this->formatRecords[$lock], $this->genPaths[$dbname]);
    }








    public function createDatabaseFiles($dbname, ?array $identity = null, ?callable $prepare = null)
    {
        $path = $this->locks->getLockPath($dbname);
        $this->lockRegistry[$path]['flags']['c'] = true;
        $this->locks->saveLockState($path, true);

        $this->sync->requireSync(null, rtrim($this->dbDir, '/'), 'dir');
        $identity = $identity ?? ['storageFormat' => \noneDB::STORAGE_FORMAT, 'databaseId' => \noneDB\Internal\Storage\StoreRecord::uuid4(), 'name' => (string)$dbname,
            'shardSize' => (int)$this->shardSize, 'createdAt' => time(), 'formatOptions' => new \stdClass()];
        $this->forgetDatabaseLayout($dbname);
        $this->removeTree($this->dbHome($dbname) . 'generations');
        if ($prepare === null) {
            $this->writeGenerationMetadata($dbname, 1, $identity, 'single');

            $dataPath = $this->dbHome($dbname) . 'generations/1/segments/main.jsonl';
            if (!$this->io->fsMkdir(dirname($dataPath)) || (!$this->io->fsTouch($dataPath) && !is_file($dataPath))) {
                throw new \RuntimeException("noneDB: cannot create database file for '{$dbname}'");
            }
            $this->sync->requireSync(null, dirname($dataPath), 'dir');
        } else {
            $dir = $this->dbHome($dbname) . 'generations/1/';
            try {
                $prepare($dir, 1);
            } catch (\Throwable $e) {
                try {
                    $this->undoCreation($dbname, $path);
                } catch (\Throwable $ignored) {

                }
                throw $e;
            }
            if ($this->bufferHoldsFile($dir)) {

                $this->lockRegistry[$path]['flags']['b'] = true;
                $this->locks->saveLockState($path);
            }
        }
        $this->writeCurrentRecord($dbname, $identity['databaseId'], 1);
        $this->writeFormatRecord($dbname, $identity);
        unset($this->lockRegistry[$path]['flags']['c']);
        $this->locks->saveLockState($path);
    }





    private function undoCreation($dbname, $path)
    {
        foreach (['CURRENT', 'generations'] as $entry) {
            $this->removeTree($this->dbHome($dbname) . $entry);
        }
        $this->forgetDatabaseLayout($dbname);
        unset($this->lockRegistry[$path]['flags']['c'], $this->lockRegistry[$path]['flags']['b']);
        $this->locks->saveLockState($path);
    }









    public function dropDatabaseFiles($dbname, $path, $request = false)
    {
        if (empty($this->lockRegistry[$path]['flags']['d'])) {
            $before = $this->lockRegistry[$path]['flags'];
            $this->lockRegistry[$path]['flags']['d'] = true;
            unset($this->lockRegistry[$path]['flags']['b'], $this->lockRegistry[$path]['flags']['j']);
            try {
                $this->locks->bumpEpoch($dbname);
            } catch (\RuntimeException $e) {
                if ($e->getCode() === \noneDB::DURABILITY_FAILED) {
                    $this->withdrawDrop($dbname, $path, $before, $e);
                }
                throw $e;
            }
        }
        $home = $this->dbHome($dbname);
        clearstatcache(true, $home . 'FORMAT');
        $removed = 0;
        if (is_file($home . 'FORMAT')) {
            if (!$this->io->fsUnlink($home . 'FORMAT')) {

                if (!$request) {
                    throw new \RuntimeException("noneDB: cannot finish the interrupted drop of database '{$dbname}': its FORMAT can't be removed");
                }
                $this->withdrawDrop($dbname, $path, $before, null);
                return ['committed' => false, 'removed' => 0, 'left' => $this->dbHomeFiles($dbname)];
            }
            $removed++;
            $this->forgetDatabaseLayout($dbname);

            $this->sync->requireSync(null, rtrim($home, '/'), 'dir', true);
        }
        foreach (['CURRENT', 'generations', 'recovery'] as $entry) {
            $removed += $this->removeTree($home . $entry);
        }

        $durable = !$this->durable || $this->sync->syncDirectory(rtrim($home, '/')) === true;
        $this->forgetDatabaseLayout($dbname);
        $this->cache->invalidateDbCaches($dbname);
        $left = $this->dbHomeFiles($dbname);
        if (empty($left) && $durable) {
            unset($this->lockRegistry[$path]['flags']['d']);

            $this->locks->saveLockState($path, false, false, $this->txnJournal->headerOf($path) === null ? '' : \noneDB\Internal\Recovery\TxnJournal::closedHeader());
        }

        return ['committed' => true, 'removed' => $removed, 'left' => $left];
    }






    private function withdrawDrop($dbname, $path, array $flags, ?\Throwable $cause)
    {
        $this->lockRegistry[$path]['flags'] = $flags;
        try {
            $this->locks->saveLockState($path, false, true);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException("noneDB: the drop of database '{$dbname}' failed and its drop flag could not be withdrawn durably: the outcome is unknown, read the state again", \noneDB::OUTCOME_UNKNOWN, $cause ?? $e);
        }
    }





    private function dbHomeFiles($dbname)
    {
        $home = $this->dbHome($dbname);
        $files = [];
        $walk = function ($dir) use (&$walk, &$files, $home) {
            foreach (@scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (is_dir($dir . $entry)) {
                    $walk($dir . $entry . '/');
                } elseif ($dir . $entry !== $home . 'LOCK') {
                    $files[] = substr($dir . $entry, strlen($home));
                }
            }
        };
        $walk($home);
        $walk = null;
        sort($files);
        return $files;
    }





    private function removeTree($path)
    {
        $path = rtrim($path, '/');
        clearstatcache(true, $path);
        if (is_file($path) || is_link($path)) {
            return $this->io->fsUnlink($path) ? 1 : 0;
        }
        if (!is_dir($path)) {
            return 0;
        }
        $removed = 0;
        foreach (@scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $removed += $this->removeTree($path . '/' . $entry);
            }
        }
        $this->io->fsRmdir($path);
        return $removed;
    }





    public function switchGeneration($dbname, callable $prepare)
    {
        $path = $this->locks->getLockPath($dbname);
        $format = $this->readFormatRecord($dbname);
        if ($format === null) {
            throw new \RuntimeException("noneDB: database '{$dbname}' does not exist", \noneDB::FORMAT_DAMAGED);
        }
        $old = $this->generationNumber($dbname);
        $new = $old + 1;
        $newDir = $this->dbHome($dbname) . 'generations/' . $new . '/';
        $this->removeTree($newDir);


        try {
            $prepare($newDir, $new);
        } catch (\Throwable $e) {
            try {
                $this->removeTree($newDir);
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }


        $this->lockRegistry[$path]['flags']['g'] = [$old, $new];
        if ($this->bufferHoldsFile($newDir)) {
            $this->lockRegistry[$path]['flags']['b'] = true;
        }
        $this->lockRegistry[$path]['epoch'] = bin2hex(random_bytes(4));
        $this->locks->saveLockState($path, true);

        $this->writeCurrentRecord($dbname, $format['databaseId'], $new);

        $oldDir = $this->dbHome($dbname) . 'generations/' . $old;
        $this->removeTree($oldDir);
        clearstatcache(true, $oldDir);
        $cleaned = !is_dir($oldDir) && (!$this->durable || $this->sync->syncDirectory($this->dbHome($dbname) . 'generations') === true);


        if ($cleaned) {
            unset($this->lockRegistry[$path]['flags']['g']);
            if (!$this->bufferHoldsFile($newDir)) {
                unset($this->lockRegistry[$path]['flags']['b']);
            }
            $this->locks->saveLockState($path);
        }
        $this->cache->invalidateDbCaches($dbname);
        $this->currentGenerations[$path] = $new;
        return $new;
    }













    public function replaceDamagedGeneration($dbname, array $identity, callable $prepare, $late = false)
    {
        $path = $this->locks->getLockPath($dbname);
        $highest = 0;
        foreach (@scandir($this->dbHome($dbname) . 'generations') ?: [] as $entry) {
            if (ctype_digit((string)$entry)) {
                $highest = max($highest, (int)$entry);
            }
        }
        $new = $highest + 1;
        $dir = $this->dbHome($dbname) . 'generations/' . $new . '/';
        try {
            $prepare($dir, $new);
        } catch (\Throwable $e) {
            try {
                $this->removeTree($dir);
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
        unset($this->lockRegistry[$path]['flags']['g'], $this->lockRegistry[$path]['flags']['b']);
        if ($this->bufferHoldsFile($dir)) {
            $this->lockRegistry[$path]['flags']['b'] = true;
        }
        if (!$late) {
            $this->locks->bumpEpoch($dbname);
        }
        $this->writeCurrentRecord($dbname, $identity['databaseId'], $new);
        if ($this->readFormatRecord($dbname) === null) {
            $this->writeFormatRecord($dbname, $identity);
        }
        $this->cache->invalidateDbCaches($dbname);
        $this->currentGenerations[$path] = $new;
        return $new;
    }





    public function restoreTargetState($dbname)
    {
        $format = $this->readFormatRecord($dbname);
        if ($format === null) {
            return empty($this->dbHomeEntries($dbname)) ? 'absent' : 'damaged';
        }
        $flags = $this->lockRegistry[$this->locks->getLockPath($dbname)]['flags'] ?? [];
        return empty($flags['g']) && $this->readCurrentRecord($dbname, $format) !== null ? 'present' : 'damaged';
    }






    public function withGenerationView($dbname, $generation, array $identity, callable $fn)
    {
        $lock = $this->locks->getLockPath($dbname);
        $saved = [$this->currentGenerations[$lock] ?? null, $this->formatRecords[$lock] ?? null];
        $this->cache->invalidateDbCaches($dbname);
        $this->currentGenerations[$lock] = $generation;
        $this->formatRecords[$lock] = ['magic' => 'NONEDB4', 'kind' => 'database'] + $identity;
        unset($this->genPaths[$dbname]);
        $this->noWrites++;
        try {
            return $fn();
        } finally {
            $this->noWrites--;
            $this->cache->invalidateDbCaches($dbname);
            unset($this->genPaths[$dbname], $this->currentGenerations[$lock], $this->formatRecords[$lock]);
            if ($saved[0] !== null) {
                $this->currentGenerations[$lock] = $saved[0];
            }
            if ($saved[1] !== null) {
                $this->formatRecords[$lock] = $saved[1];
            }
        }
    }




    public function bufferHoldsFile($dir)
    {
        if (!is_dir($dir . 'buffer')) {
            return false;
        }
        foreach (@scandir($dir . 'buffer') ?: [] as $entry) {
            if ($entry === 'pending.jsonl' || preg_match('/^flushing\.\d+\.jsonl$/', $entry) === 1) {
                return true;
            }
        }
        return false;
    }




    public function recoverGenerationSwitch($dbname, $path)
    {
        [$old, $new] = $this->lockRegistry[$path]['flags']['g'];
        $this->forgetDatabaseLayout($dbname);
        $format = $this->readFormatRecord($dbname);
        $current = $format === null ? null : $this->readCurrentRecord($dbname, $format);
        if ($current === null || !in_array($current['generation'], [$old, $new], true)) {
            $this->forgetDatabaseLayout($dbname);
            throw new \RuntimeException("noneDB: database '{$dbname}' is damaged: a generation switch from {$old} to {$new} was interrupted and CURRENT is invalid; neither generation is removed (restore a backup, see docs/OPERATIONS.md)", \noneDB::FORMAT_DAMAGED);
        }
        $obsolete = $current['generation'] === $new ? $old : $new;
        $obsoleteDir = $this->dbHome($dbname) . 'generations/' . $obsolete;
        $this->removeTree($obsoleteDir);
        clearstatcache(true, $obsoleteDir);
        if (is_dir($obsoleteDir)) {


            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'generation-cleanup-failed', 'committed' => $current['generation'], 'left' => $obsolete]);
        } else {
            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'generation-recovered', 'committed' => $current['generation'], 'removed' => $obsolete]);
        }
        unset($this->lockRegistry[$path]['flags']['g']);
        $this->locks->saveLockState($path);
        $this->cache->invalidateDbCaches($dbname);
        $this->currentGenerations[$path] = $current['generation'];
    }
}
}
namespace noneDB\Internal\Storage {

use function array_chunk, array_key_first, array_key_last, array_keys, array_pop, explode, asort, bin2hex, clearstatcache, count, filesize, end, fclose, file_exists, file_get_contents, fopen, fread, fseek, implode,
fstat, is_array, is_int, is_string, json_decode, ksort, max, random_bytes, reset, sort, strlen, substr;

use const LOCK_SH, SEEK_SET, SORT_NUMERIC;




final class RecordIO
{

    private $k;

    private $rt;

    private $appendMismatch;
    private $indexCache;
    private $fieldIndexCache;
    private $cacheTouch;
    private $sessionLimit;
    private $cacheTick;
    private $cacheGrew;
    private $verifiedIndexes;
    private $writableIndexes;
    private $lockRegistry;
    private $checkpoints;
    private $io;
    private $locks;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->checkpoints, $this->io, $this->locks, $this->segments);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->appendMismatch = &$k->appendMismatch;
        $this->indexCache = &$k->indexCache;
        $this->fieldIndexCache = &$k->fieldIndexCache;
        $this->cacheTouch = &$rt->cacheTouch;
        $this->sessionLimit = &$rt->sessionLimit;
        $this->cacheTick = &$rt->cacheTick;
        $this->cacheGrew = &$rt->cacheGrew;
        $this->verifiedIndexes = &$k->verifiedIndexes;
        $this->writableIndexes = &$k->writableIndexes;
        $this->lockRegistry = &$rt->lockRegistry;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->checkpoints = null;
        $this->io = null;
        $this->locks = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }






    private const SPAN = 262144;









    public function readJsonlRecordsBatch($path, $positions, $lengths, &$mismatch = false, $held = null)
    {
        $mismatch = false;
        if (empty($positions)) {
            return [];
        }

        if (count($positions) === 1) {

            $key = array_key_first($positions);
            $length = (int)($lengths[$key] ?? 0);
            if ($length > self::SPAN) {
                clearstatcache(true, $path);
                $length = $positions[$key] + $length > (int)@filesize($path) ? 0 : $length;
            }
            $json = $length <= 0 ? false : ($held !== null && $positions[$key] + $length <= strlen($held)
                ? substr($held, $positions[$key], $length) : @file_get_contents($path, false, null, (int)$positions[$key], $length));
            $record = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($record) || !isset($record['key']) || $record['key'] !== (int)$key) {
                $mismatch = true;
                return [];
            }
            return [$key => $record];
        }

        $records = [];
        $bufferSize = 65536;
        $buffer = '';
        $bufferStart = -1;
        $bufferEnd = -1;


        $inOrder = true;
        $previous = -1;
        foreach ($positions as $position) {
            if ($position < $previous) {
                $inOrder = false;
                break;
            }
            $previous = $position;
        }
        if (!$inOrder) {
            asort($positions, SORT_NUMERIC);
        }




        $first = (int)reset($positions);
        $lastKey = array_key_last($positions);
        $spanEnd = (int)$positions[$lastKey] + (int)($lengths[$lastKey] ?? 0);
        $handle = null;
        if ($held !== null && $spanEnd <= strlen($held)) {
            $buffer = $held;
            $bufferStart = 0;
            $bufferEnd = strlen($held);
        } elseif ($spanEnd - $first <= self::SPAN) {
            $buffer = $spanEnd > $first ? @file_get_contents($path, false, null, $first, $spanEnd - $first) : '';
            if (!is_string($buffer)) {
                $mismatch = true;
                return [];
            }
            $bufferStart = $first;
            $bufferEnd = $first + strlen($buffer);
        } else {
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                $mismatch = true;
                return [];
            }
            $fileEnd = (int)(fstat($handle)['size'] ?? 0);
        }
        $dense = (int)end($positions) - $first <= ($bufferSize >> 2) * (count($positions) - 1);
        $keys = $dense ? null : array_keys($positions);
        $i = 0;
        foreach ($positions as $key => $offset) {
            $offset = (int)$offset;
            $length = (int)($lengths[$key] ?? 0);
            if ($length <= 0) {
                $mismatch = true;
                $i++;
                continue;
            }

            if ($offset >= $bufferStart && ($offset + $length) <= $bufferEnd) {
                $json = substr($buffer, $offset - $bufferStart, $length);
            } elseif ($handle === null || $offset + $length > $fileEnd) {
                $mismatch = true;
                $i++;
                continue;
            } else {
                if ($dense) {
                    $near = true;
                } else {
                    $next = $keys[$i + 1] ?? null;
                    $near = $next !== null && (int)$positions[$next] + (int)($lengths[$next] ?? 0) <= $offset + $bufferSize;
                }
                fseek($handle, $offset, SEEK_SET);
                $buffer = (string)fread($handle, $near ? max($length, $bufferSize) : $length);
                $bufferStart = $offset;
                $bufferEnd = $offset + strlen($buffer);
                $json = substr($buffer, 0, $length);
            }

            if (!$dense) {
                $i++;
            }
            $record = json_decode((string)$json, true);
            if (!is_array($record) || !isset($record['key']) || $record['key'] !== (int)$key) {
                $mismatch = true;
                continue;
            }
            $records[$key] = $record;
        }

        if ($handle !== null) {
            fclose($handle);
        }
        return $records;
    }


    public const BATCH = 10000;










    public function eachSegmentBatch($dbname, $shardId, $keys = null, $index = null)
    {
        $index = $index ?? ($keys === null ? $this->checkpoints->decodedIndex($dbname, $shardId) : $this->checkpoints->readJsonlIndex($dbname, $shardId));
        if ($index === null) {
            return [];
        }
        if (($keys === null ? KeyIndex::count($index) : count($keys)) <= self::BATCH) {
            $records = $this->readSegmentRecords($dbname, $shardId, $keys, $index);
            return empty($records) ? [] : [$records];
        }


        return $this->segmentBatches($dbname, $shardId, $keys, KeyIndex::materialize($index));
    }






    private function &segmentBatches($dbname, $shardId, $keys, array $index)
    {
        if ($keys === null) {
            $keys = array_keys($index['p']);
            sort($keys, SORT_NUMERIC);
        }
        foreach (array_chunk($keys, self::BATCH) as $chunk) {
            $records = $this->readSegmentRecords($dbname, $shardId, $chunk, $index);
            if (!empty($records)) {
                yield $records;
            }
        }
    }








    public function readSegmentRecords($dbname, $shardId, $keys = null, $index = null)
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $index = $attempt > 0 ? $this->checkpoints->repairSegmentIndex($dbname, $shardId, true)
                : ($index ?? ($keys === null ? $this->checkpoints->decodedIndex($dbname, $shardId) : $this->checkpoints->readJsonlIndex($dbname, $shardId)));
            if ($index === null) {
                return [];
            }
            if ($keys !== null && $index['kb'] === '') {

                $positions = [];
                foreach ($keys as $key) {
                    if (isset($index['p'][$key])) {
                        $positions[$key] = $index['p'][$key];
                    }
                }
                $lengths = $index['l'];
            } else {
                [$positions, $lengths] = KeyIndex::locate($index, $keys);
            }
            $dataPath = $index['dp'] ?? $this->segments->segDataPath($dbname, $shardId);
            if ($keys !== null && $index['kb'] !== '' && count($keys) >= 16) {
                $this->checkpoints->noteLookups($dataPath, count($keys));
            }
            if ($keys === null && (int)$index['d'] === 0 && (int)$index['t'] === 0 && ($records = $this->liveLines($dataPath, $positions, (int)$index['s'])) !== null) {
                return $records;
            }
            $mismatch = false;
            $held = null;
            if (empty($index['few']) && ($this->sessionLimit ?? ($this->sessionLimit = \noneDB\Internal\Cache\CacheManager::cacheLimitBytes())) > 0) {
                $held = $this->heldData($dbname, $dataPath, $index);
            }
            $records = $this->readJsonlRecordsBatch($dataPath, $positions, $lengths, $mismatch, $held);
            if (!$mismatch) {
                ksort($records, SORT_NUMERIC);
                return $records;
            }
            unset($this->fieldIndexCache[$dataPath]);
        }
        throw new \RuntimeException("noneDB: data file of database '{$dbname}' is corrupt and could not be repaired");
    }









    private function liveLines($path, array $positions, $size)
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return null;
        }
        $records = [];
        $carry = '';
        $at = 0;
        $last = -1;
        $sorted = true;
        for ($left = $size; $left > 0; $left -= strlen($chunk)) {
            $chunk = (string)fread($fp, $left < 65536 ? $left : 65536);
            if ($chunk === '') {
                break;
            }
            $lines = explode("\n", $carry . $chunk);
            $carry = array_pop($lines);
            foreach ($lines as $line) {
                $record = json_decode($line, true);
                $key = $record['key'] ?? null;
                if (!is_int($key) || ($positions[$key] ?? -1) !== $at) {
                    fclose($fp);
                    return null;
                }
                $records[$key] = $record;
                $sorted = $sorted && $key > $last;
                $last = $key;
                $at += strlen($line) + 1;
            }
        }
        fclose($fp);
        if (count($records) !== count($positions)) {
            return null;
        }
        if (!$sorted) {
            ksort($records, SORT_NUMERIC);
        }
        return $records;
    }


    private const HELD_BYTES_PER_USE = 131072;









    private function heldData($dbname, $dataPath, array $index)
    {
        $entry = $this->fieldIndexCache[$dataPath] ?? null;
        if ($entry !== null) {
            if ($entry['e'] === $index['e']) {
                $this->cacheTouch[$dataPath] = ++$this->cacheTick;
                return $entry['raw'];
            }
            unset($this->fieldIndexCache[$dataPath]);
        }
        $size = (int)$index['s'];
        if ($index['e'] === null || $index['uses'] < 2 || $index['uses'] * self::HELD_BYTES_PER_USE < $size
            || ($this->lockRegistry[$this->locks->getLockPath($dbname)]['mode'] ?? null) !== LOCK_SH
            || !\noneDB\Internal\Cache\CacheManager::decodeFits(2 * $size)) {
            return null;
        }
        $raw = @file_get_contents($dataPath, false, null, 0, $size);
        if (!is_string($raw) || strlen($raw) !== $size) {
            return null;
        }
        $this->fieldIndexCache[$dataPath] = ['kind' => 'data', 'e' => $index['e'], 'raw' => $raw];
        $this->cacheTouch[$dataPath] = ++$this->cacheTick;
        $this->cacheGrew = true;
        return $raw;
    }






    public function appendSegmentRecords($dbname, $shardId, array &$index, array $records)
    {
        if (empty($records)) {
            return;
        }
        $lines = $this->io->withExactFloats(function () use ($records) {
            $lines = [];
            foreach ($records as $key => $record) {
                unset($record['key']);
                $record['key'] = (int)$key;
                $lines[$key] = $this->io->encodeRecord($record);
            }
            return $lines;
        });

        $this->locks->markIndexesPending($dbname, $shardId);
        $buffer = implode("\n", $lines) . "\n";
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        $offset = $this->io->appendToFile($dataPath, $buffer, $dbname, $index['s'] ?? null, $shardId);
        if ($offset === false) {
            $this->failedAppend($dbname, $shardId);
        }
        $index['s'] = $offset + strlen($buffer);
        $index['d'] += KeyIndex::setLines($index, $lines, $offset);
        $index['tl'] = (int)$index['tl'] + count($lines);
    }




    public function appendTombstones($dbname, $shardId, array &$index, array $keys)
    {
        if (empty($keys)) {
            return;
        }
        $this->locks->markIndexesPending($dbname, $shardId);
        $buffer = '';
        foreach ($keys as $key) {
            $buffer .= '{"__nonedb_deleted":' . (int)$key . "}\n";
        }
        $offset = $this->io->appendToFile($this->segments->segDataPath($dbname, $shardId), $buffer, $dbname, $index['s'] ?? null, $shardId);
        if ($offset === false) {
            $this->failedAppend($dbname, $shardId);
        }
        $index['s'] = $offset + strlen($buffer);
        $index['d'] += KeyIndex::removeMany($index, $keys);
        $index['t'] = (int)$index['t'] + count($keys);
        $index['tl'] = (int)$index['tl'] + count($keys);
    }






    private function failedAppend($dbname, $shardId)
    {
        if ($this->appendMismatch) {
            $path = $this->checkpoints->getJsonlIndexPath($dbname, $shardId);
            unset($this->indexCache[$path], $this->verifiedIndexes[$path], $this->writableIndexes[$path]);
            throw new \RuntimeException("noneDB: data file of database '{$dbname}' changed unexpectedly; nothing was written, its index is rebuilt on the next access");
        }
        throw new \RuntimeException("noneDB: failed to write data of database '{$dbname}'");
    }







    public function createJsonlDatabase($dbname, $shardId = null)
    {
        $path = $this->segments->segDataPath($dbname, $shardId);
        clearstatcache(true, $path);
        if (!file_exists($path) && !$this->io->fsTouch($path)) {
            throw new \RuntimeException("noneDB: cannot create data file of database '{$dbname}'");
        }
        $index = $this->checkpoints->newJsonlIndex();
        $index['e'] = bin2hex(random_bytes(4));
        $this->indexCache[\noneDB\Internal\Storage\Checkpoints::ckptPath($path)] = $index;
        $this->verifiedIndexes[\noneDB\Internal\Storage\Checkpoints::ckptPath($path)] = true;


        $this->lockRegistry[$this->locks->getLockPath($dbname)]['touched'][$shardId === null ? 'main' : $shardId] = $shardId;
        return true;
    }
}
}
namespace noneDB\Internal\Storage {

use function array_column, array_map, clearstatcache, count, file_exists, in_array, intdiv, is_file, preg_match,
scandir, strlen, strncmp, strrpos, substr;




final class Segments
{

    private $k;

    private $rt;

    private $currentGenerations;
    private $formatRecords;
    private $genPaths;
    private $generationFiles;
    private $lockPaths;
    private $shardSize;
    private $layout;
    private $shardMeta;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->layout, $this->shardMeta);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->currentGenerations = &$k->currentGenerations;
        $this->formatRecords = &$k->formatRecords;
        $this->genPaths = &$k->genPaths;
        $this->generationFiles = &$k->generationFiles;
        $this->lockPaths = &$k->lockPaths;
        $this->shardSize = &$k->shardSize;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->layout = null;
        $this->shardMeta = null;
        $this->k = null;
        $this->rt = null;
    }





    public function getDataPath($dbname)
    {
        return $this->segDataPath($dbname, null);
    }




















    public function listFilesWithPrefix($prefix, $regex = null)
    {
        $slash = strrpos($prefix, '/');
        $dir = substr($prefix, 0, $slash + 1);
        $start = substr($prefix, $slash + 1);
        $length = strlen($start);
        $files = [];
        foreach (@scandir($dir) ?: [] as $file) {
            if ($file !== '.' && $file !== '..' && strncmp($file, $start, $length) === 0
                && ($regex === null || preg_match($regex, substr($file, $length)) === 1)) {
                $files[] = $dir . $file;
            }
        }
        return $files;
    }




    public function getShardPath($dbname, $shardId)
    {
        return $this->segDataPath($dbname, (int)$shardId);
    }




    public function segDataPath($dbname, $shardId)
    {
        $k = $shardId ?? -1;

        $paths = $this->genPaths[$dbname] ?? null;
        if (isset($paths['seg'][$k]) && $paths['gen'] === ($this->currentGenerations[$this->lockPaths[$dbname]] ?? null)) {
            return $paths['seg'][$k];
        }
        $dir = $this->layout->genDir($dbname);
        return $this->genPaths[$dbname]['seg'][$k] ?? ($this->genPaths[$dbname]['seg'][$k] = $dir . 'segments/' . \noneDB\Internal\Storage\Layout::segmentName($shardId) . '.jsonl');
    }








    public const SHARDS = 1;
    public const RULES = 4;
    public const INDEXES = 16;
    private const FILES = [self::SHARDS => 'shards.json', self::RULES => 'rules', self::INDEXES => 'indexes.json'];






    public function isSharded($dbname)
    {

        $paths = $this->genPaths[$dbname] ?? null;
        if ($paths !== null && $paths['gen'] === ($this->currentGenerations[$this->lockPaths[$dbname]] ?? null)) {
            $files = $this->generationFiles[$paths['dir']] ?? 0;
            if (($files & self::SHARDS) !== 0) {
                return ($files & (self::SHARDS << 1)) !== 0;
            }
        }
        return ($this->lookFor($dbname, self::SHARDS) & (self::SHARDS << 1)) !== 0;
    }









    public function files($dbname, int $mask): int
    {
        $paths = $this->genPaths[$dbname] ?? null;
        if ($paths !== null && $paths['gen'] === ($this->currentGenerations[$this->lockPaths[$dbname]] ?? null)) {
            $files = $this->generationFiles[$paths['dir']] ?? 0;
            if (($files & $mask) === $mask) {
                return $files;
            }
        }
        $files = 0;
        foreach (self::FILES as $file => $name) {
            if (($mask & $file) !== 0) {
                $files |= $this->lookFor($dbname, $file);
            }
        }
        return $files;
    }

    public function has($dbname, int $file): bool
    {
        $paths = $this->genPaths[$dbname] ?? null;
        if ($paths !== null && $paths['gen'] === ($this->currentGenerations[$this->lockPaths[$dbname]] ?? null)) {
            $files = $this->generationFiles[$paths['dir']] ?? 0;
            if (($files & $file) !== 0) {
                return ($files & ($file << 1)) !== 0;
            }
        }
        return ($this->lookFor($dbname, $file) & ($file << 1)) !== 0;
    }




    private function lookFor($dbname, int $file): int
    {
        $dir = $this->layout->genDir($dbname);
        $files = $this->generationFiles[$dir] ?? 0;
        if (($files & $file) === 0) {
            $path = $dir . self::FILES[$file];
            clearstatcache(true, $path);

            $files |= ($file === self::INDEXES ? is_file($path) : file_exists($path)) ? $file * 3 : $file;
            if (isset($this->rt->lockRegistry[$this->lockPaths[$dbname] ?? ''])) {


                $this->generationFiles[$dir] = $files;
            }
        }
        return $files;
    }




    public function noteFile($dbname, int $file, bool $there): void
    {
        $dir = $this->layout->genDir($dbname);
        $this->generationFiles[$dir] = (($this->generationFiles[$dir] ?? 0) & ~($file * 3)) | ($there ? $file * 3 : $file);
    }




    public function dbExists($dbname)
    {

        return isset($this->formatRecords[$this->lockPaths[$dbname] ?? '']) || $this->layout->dbPresent($dbname);
    }





    public function shardSizeOf($dbname)
    {
        $format = $this->layout->readFormatRecord($dbname);
        return $format !== null ? (int)$format['shardSize'] : (int)$this->shardSize;
    }




    public function listSegments($dbname)
    {
        if ($this->isSharded($dbname)) {
            $meta = $this->shardMeta->getCachedMeta($dbname);
            if ($meta === null) {
                throw new \RuntimeException("noneDB: metadata of sharded database '{$dbname}' is unreadable");
            }
            return array_map('intval', array_column($meta['shards'], 'id'));
        }
        return $this->layout->dbPresent($dbname) ? [null] : [];
    }


    public function segmentCount($dbname)
    {
        if ($this->isSharded($dbname)) {
            $meta = $this->shardMeta->getCachedMeta($dbname);
            return $meta === null ? 0 : count($meta['shards']);
        }
        return $this->layout->dbPresent($dbname) ? 1 : 0;
    }


    public const FEW_SEGMENTS = 16;





    public function segmentForKey($dbname, $key)
    {
        if (!$this->isSharded($dbname)) {
            return null;
        }
        $shardId = intdiv($key, $this->shardSizeOf($dbname));
        return in_array($shardId, $this->listSegments($dbname), true) ? $shardId : false;
    }
}
}
namespace noneDB\Internal\Storage {

use function array_fill, array_multisort, array_pop, array_splice, count, fclose, fopen, fread, fwrite, intdiv, is_array,
is_string, max, memory_get_usage, min, pack, restore_error_handler, rewind, serialize, set_error_handler, strlen,
unpack, unserialize;

use const SORT_ASC, SORT_DESC, SORT_NUMERIC, SORT_REGULAR;












final class SortRuns
{

    public const MIN_RUN_BYTES = 8388608;
    public const MAX_RUN_BYTES = 268435456;

    public const MERGE_WIDTH = 64;


    private $orders;

    private $columns;
    private $bytes = 0;
    private $budget;

    private $runs = [];


    public function __construct(array $orders)
    {
        $this->orders = [];
        foreach ($orders as $order) {
            $this->orders[] = $order === 'desc' ? SORT_DESC : SORT_ASC;
        }
        $this->columns = array_fill(0, 2 * count($this->orders) + 1, []);
        $this->budget = self::budget();
    }





    public static function budget(): int
    {
        $limit = 2 * \noneDB\Internal\Cache\CacheManager::memoryLimitHalf();
        if ($limit === 0) {
            return self::MAX_RUN_BYTES;
        }
        return min(self::MAX_RUN_BYTES, max(self::MIN_RUN_BYTES, intdiv($limit - memory_get_usage(), 8)));
    }




    public function add(array $columns, int $key): void
    {
        $bytes = 48;
        foreach ($columns as $i => $value) {
            $this->columns[$i][] = $value;
            $bytes += is_string($value) ? 56 + strlen($value) : 16;
        }
        $this->columns[count($columns)][] = $key;
        $this->bytes += $bytes;
        if ($this->bytes >= $this->budget) {
            $this->runs[] = $this->writeRun($this->sortedRows());
        }
    }





    public function keys(): \Generator
    {
        if ($this->runs === []) {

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
        return $run;
    }


    private function writeBytes($run, string $bytes): void
    {
        if ($bytes === '') {
            return;
        }
        $written = fwrite($run, $bytes);
        if ($written !== strlen($bytes)) {
            throw new \RuntimeException('noneDB: cannot write a temporary file for a sort (is the disk full?)');
        }
    }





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
}
namespace noneDB\Internal\Storage {

use function array_is_list, array_slice, array_unique, array_values, bin2hex, chr, clearstatcache, count,
dirname, fclose, fflush, file_get_contents, file_put_contents, flock, fopen, fwrite, hash, hash_equals,
hash_hmac, implode, in_array, is_array, is_dir, is_file, is_int, is_link, is_string, json_decode, json_encode,
ord, preg_match, random_bytes, scandir, sort, strlen, substr, time, unlink;

use const FILE_APPEND, JSON_PRESERVE_ZERO_FRACTION, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, LOCK_EX,
LOCK_NB, LOCK_SH, LOCK_UN, PREG_OFFSET_CAPTURE, SORT_STRING;




final class StoreRecord
{

    private $k;

    private $rt;

    private $dbDir;
    private $hashCache;
    private $maintenanceDepth;
    private $metrics;
    private $noWrites;
    private $storeLocks;
    private $storeState;
    private $cache;
    private $config;
    private $io;
    private $locks;
    private $recovery;
    private $sync;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->config, $this->io, $this->locks, $this->recovery, $this->sync);
    }





    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->dbDir = &$k->dbDir;
        $this->hashCache = &$k->hashCache;
        $this->maintenanceDepth = &$rt->maintenanceDepth;
        $this->metrics = &$rt->metrics;
        $this->noWrites = &$rt->noWrites;
        $this->storeLocks = &$rt->storeLocks;
        $this->storeState = &$rt->storeState;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->cache = null;
        $this->config = null;
        $this->io = null;
        $this->locks = null;
        $this->recovery = null;
        $this->sync = null;
        $this->k = null;
        $this->rt = null;
    }





    public function keyCheck()
    {
        return substr(hash_hmac('sha256', 'nonedb4/key', (string)$this->config->getSecretKey()), 0, 32);
    }

    public static function keyCheckOf($key)
    {
        return substr(hash_hmac('sha256', 'nonedb4/key', (string)$key), 0, 32);
    }


    public const NAMES_KEPT = 4096;




    public function locator($dbname)
    {
        $cacheKey = $this->cache->getKeyFingerprint() . '|' . $dbname;
        if (isset($this->hashCache[$cacheKey])) {
            return $this->hashCache[$cacheKey];
        }
        if (count($this->hashCache) >= self::NAMES_KEPT) {
            $this->hashCache = [];
        }
        return $this->hashCache[$cacheKey] = self::locatorOf($dbname, (string)$this->config->getSecretKey());
    }

    public static function locatorOf($dbname, $key)
    {
        return substr(hash_hmac('sha256', 'nonedb4/db/' . $dbname, (string)$key), 0, 32);
    }




    public static function sealRecord(array $record)
    {
        unset($record['checksum']);
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
        $json = json_encode($record, $flags);
        if ($json === false) {
            throw new \RuntimeException('noneDB: cannot encode a metadata record');
        }
        $record['checksum'] = hash('sha256', $json . "\n");
        return json_encode($record, $flags) . "\n";
    }






    public static function openRecord($raw, $kind)
    {
        if (!is_string($raw) || $raw === '' || substr($raw, -1) !== "\n"
            || preg_match('/,"checksum":"([0-9a-f]{64})"\}\n\z/', $raw, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $body = substr($raw, 0, $m[0][1]) . "}\n";
        if (!hash_equals(hash('sha256', $body), $m[1][0])) {
            return null;
        }
        $record = json_decode(substr($raw, 0, -1), true);
        if (!is_array($record) || ($record['magic'] ?? null) !== 'NONEDB4' || ($record['kind'] ?? null) !== $kind) {
            return null;
        }
        unset($record['checksum']);
        return $record;
    }




    public function readStoreCopy($name)
    {
        $path = $this->dbDir . $name;
        $raw = @file_get_contents($path);
        if ($raw === false) {
            clearstatcache(true, $path);
            return [is_file($path), null, null];
        }
        return [true, $this->validStoreRecord($raw), $raw];
    }

    private function validStoreRecord($raw)
    {
        $record = self::openRecord($raw, 'store');
        $valid = $record !== null && ($record['storageFormat'] ?? null) === \noneDB::STORAGE_FORMAT
            && is_string($record['storeId'] ?? null) && is_int($record['seq'] ?? null) && $record['seq'] >= 1
            && is_array($record['keys'] ?? null) && array_is_list($record['keys']);
        if ($valid) {
            $keys = $record['keys'];
            foreach ($keys as $keyCheck) {
                if (!is_string($keyCheck) || preg_match('/^[0-9a-f]{32}$/', $keyCheck) !== 1) {
                    $valid = false;
                }
            }
            $sorted = array_values(array_unique($keys));
            sort($sorted, SORT_STRING);
            $valid = $valid && $sorted === $keys;
        }
        return $valid ? $record : null;
    }






    public function loadStoreRecord()
    {
        [$exists1, $copy1, $raw1] = $this->readStoreCopy('STORE');
        $raw2 = $raw1 === null ? false : @file_get_contents($this->dbDir . 'STORE.2');
        if ($raw1 !== null && $raw2 === $raw1) {
            $copy2 = $copy1;
            $exists2 = true;
        } else {
            [$exists2, $copy2] = $raw2 === false ? $this->readStoreCopy('STORE.2') : [true, $this->validStoreRecord($raw2)];
        }
        if (!$exists1 && !$exists2) {
            return null;
        }
        if ($copy1 !== null && $copy2 !== null) {
            if ($copy1 === $copy2) {
                return $copy1;
            }
            throw new \RuntimeException("noneDB: the store record in {$this->dbDir} is damaged (its two copies differ)", \noneDB::FORMAT_DAMAGED);
        }
        $valid = $copy1 ?? $copy2;
        if ($valid === null) {
            throw new \RuntimeException("noneDB: the store record in {$this->dbDir} is damaged; see repairStore()", \noneDB::FORMAT_DAMAGED);
        }
        $held = $this->storeLocks[$this->dbDir]['mode'] ?? null;
        if ($this->noWrites === 0 && $held !== LOCK_SH) {

            $this->withStoreLock(LOCK_EX, function () use ($valid) {
                [, $again1] = $this->readStoreCopy('STORE');
                [, $again2] = $this->readStoreCopy('STORE.2');
                if ($again1 === null || $again2 === null) {
                    $this->writeStoreCopies($valid);
                    $this->logStoreEvent(['action' => 'store-copy-repaired', 'seq' => $valid['seq']]);
                }
            });
        }
        return $valid;
    }




    public function writeStoreCopies(array $record)
    {
        $content = self::sealRecord($record);
        foreach (['STORE.2', 'STORE'] as $name) {
            if (!$this->writeStoreFile($this->dbDir . $name, $content)) {
                throw new \RuntimeException("noneDB: cannot write the store record {$name} in {$this->dbDir}");
            }
        }
    }









    public function writeStoreFile($path, $content)
    {
        $this->recovery->removeStaleTemp($path);
        $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
        $fp = @fopen($tmp, 'xb');
        if ($fp === false) {
            return false;
        }
        $this->io->setPermissions($tmp);
        $ok = fwrite($fp, $content) === strlen($content) && fflush($fp);
        $synced = $ok && $this->sync->trySync($fp, $tmp);
        fclose($fp);
        if (!$ok || !$synced) {
            @unlink($tmp);
            if ($ok) {
                throw $this->sync->failure('file', $path, false);
            }
            return false;
        }
        if (!$this->sync->renameWithRetry($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        clearstatcache(true, $path);
        $this->sync->requireSync(null, dirname($path), 'dir', true);
        return true;
    }




    public function logStoreEvent(array $event)
    {
        $dir = $this->dbDir . '.nonedb-maintenance';
        if (!is_dir($dir) && !$this->io->makeDirectory($dir)) {
            return;
        }
        $created = !is_file($dir . '/log.jsonl');
        if (@file_put_contents($dir . '/log.jsonl', json_encode(['t' => time()] + $event, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX) !== false) {
            if ($created) {
                $this->io->setPermissions($dir . '/log.jsonl');
            }
            $this->metrics['recoveryEvents']++;
            $this->metrics['recoveryActions'][$event['action']] = ($this->metrics['recoveryActions'][$event['action']] ?? 0) + 1;
        }
    }




    public function withStoreLock($mode, callable $fn, $nonBlocking = false)
    {
        $dir = $this->dbDir;
        if (isset($this->storeLocks[$dir])) {
            if ($mode === LOCK_EX && $this->storeLocks[$dir]['mode'] !== LOCK_EX) {
                throw new \LogicException('noneDB: STORE.LOCK is held shared and cannot be upgraded');
            }
            $this->storeLocks[$dir]['depth']++;
            try {
                return $fn();
            } finally {
                $this->storeLocks[$dir]['depth']--;
            }
        }
        if (!is_dir($dir) && !$this->io->makeDirectory($dir)) {
            throw new \RuntimeException("noneDB: cannot create database directory {$dir}");
        }
        $created = !is_file($dir . 'STORE.LOCK');
        $fp = @fopen($dir . 'STORE.LOCK', 'c+be');
        if ($fp !== false && $created) {
            $this->io->setPermissions($dir . 'STORE.LOCK');
        }
        if ($fp === false) {
            throw new \RuntimeException("noneDB: cannot open the store lock in {$dir}", \noneDB::LOCK_FAILED);
        }
        try {
            if ($nonBlocking) {
                if (!flock($fp, $mode | LOCK_NB)) {
                    throw new \RuntimeException("noneDB: the store in {$dir} is in use", \noneDB::MAINTENANCE_BUSY);
                }
            } else {
                $this->locks->acquireFlock($fp, $mode, 'STORE');
            }
        } catch (\Throwable $e) {
            fclose($fp);
            throw $e;
        }
        $this->storeLocks[$dir] = ['fp' => $fp, 'mode' => $mode, 'depth' => 1];
        try {
            return $fn();
        } finally {
            unset($this->storeLocks[$dir]);
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }






    private function foreignEntries($withStore)
    {
        $foreign = [];
        foreach (@scandir($this->dbDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (in_array($entry, ['.htaccess', 'index.html', '.gitkeep', '.gitignore', '.DS_Store', 'STORE.LOCK'], true)
                || preg_match('/^STORE(\.2)?\.tmp[0-9a-f]{8}$/', $entry) === 1) {
                continue;
            }
            if ($withStore && (in_array($entry, ['STORE', 'STORE.2', '.nonedb-maintenance', '.nonedb-retained'], true)
                || (preg_match('/^[0-9a-f]{32}\.ndb4$/', $entry) === 1 && is_dir($this->dbDir . $entry) && !is_link($this->dbDir . $entry)))) {
                continue;
            }
            $foreign[] = $entry;
        }
        return $foreign;
    }




    public function checkMaintenanceJournal()
    {
        if ($this->maintenanceDepth > 0) {
            return;
        }
        $journal = $this->dbDir . '.nonedb-maintenance/journal.json';
        clearstatcache(true, $journal);
        if (is_file($journal)) {
            throw new \RuntimeException("noneDB: maintenance of the store in {$this->dbDir} is in progress or was interrupted; run it again to finish", \noneDB::MAINTENANCE_IN_PROGRESS);
        }
    }





    public function openStore($create)
    {
        $dir = $this->dbDir;
        $keyCheck = $this->keyCheck();
        if (isset($this->storeState[$dir][$keyCheck])) {
            return true;
        }
        $this->checkMaintenanceJournal();
        $record = $this->loadStoreRecord();
        if ($record === null && !empty($this->foreignEntries(false))) {


            $record = $this->storeRecordUnderExistingLock();
            if ($record === null) {
                throw $this->missingStoreError($this->foreignEntries(false));
            }
        }
        if ($record === null) {
            if (!$create || $this->noWrites > 0) {
                return false;
            }
            $this->withStoreLock(LOCK_EX, function () use ($keyCheck, &$record) {
                $record = $this->loadStoreRecord();
                if ($record !== null) {
                    return;
                }
                $foreign = $this->foreignEntries(false);
                if (!empty($foreign)) {
                    throw $this->missingStoreError($foreign);
                }
                foreach (@scandir($this->dbDir) ?: [] as $entry) {
                    if (preg_match('/^STORE(\.2)?\.tmp[0-9a-f]{8}$/', $entry) === 1) {
                        @unlink($this->dbDir . $entry);
                    }
                }
                $record = ['magic' => 'NONEDB4', 'kind' => 'store', 'storageFormat' => \noneDB::STORAGE_FORMAT,
                    'storeId' => self::uuid4(), 'seq' => 1, 'keys' => [$keyCheck]];
                $this->writeStoreCopies($record);
                foreach (['.htaccess' => "Require all denied\nDeny from all\n", 'index.html' => ''] as $name => $content) {
                    if (@file_put_contents($this->dbDir . $name, $content) !== false) {
                        $this->io->setPermissions($this->dbDir . $name);
                    }
                }
            });
        }
        if (!in_array($keyCheck, $record['keys'], true)) {
            throw new \RuntimeException("noneDB: the configured secretKey is not registered for the store in {$dir}", \noneDB::KEY_NOT_REGISTERED);
        }
        $this->storeState[$dir][$keyCheck] = true;
        return true;
    }





    private function storeRecordUnderExistingLock()
    {
        $dir = $this->dbDir;
        if (isset($this->storeLocks[$dir])) {
            return $this->loadStoreRecord();
        }
        $fp = @fopen($dir . 'STORE.LOCK', 'rb');
        if ($fp === false) {
            return null;
        }
        try {
            $this->locks->acquireFlock($fp, LOCK_SH, 'STORE');
            $this->storeLocks[$dir] = ['fp' => $fp, 'mode' => LOCK_SH, 'depth' => 1];
            try {
                return $this->loadStoreRecord();
            } finally {
                unset($this->storeLocks[$dir]);
                flock($fp, LOCK_UN);
            }
        } finally {
            fclose($fp);
        }
    }





    public function withStoreRevalidated($create, callable $fn)
    {
        if (!$this->storeExists() && !$this->openStore($create)) {
            return $fn();
        }
        return $this->withStoreLock(LOCK_SH, function () use ($fn) {

            $this->checkMaintenanceJournal();
            $record = $this->loadStoreRecord();
            if ($record === null || !in_array($this->keyCheck(), $record['keys'], true)) {
                unset($this->storeState[$this->dbDir]);
                throw new \RuntimeException("noneDB: the configured secretKey is not registered for the store in {$this->dbDir}", \noneDB::KEY_NOT_REGISTERED);
            }
            $foreign = $this->foreignEntries(true);
            if (!empty($foreign)) {
                throw $this->unsupportedFormat($foreign);
            }
            return $fn();
        });
    }





    private function missingStoreError(array $foreign)
    {
        foreach ($foreign as $entry) {
            if (preg_match('/^[0-9a-f]{32}\.ndb4$/', $entry) === 1 || $entry === '.nonedb-maintenance' || $entry === 'STORE' || $entry === 'STORE.2') {
                return new \RuntimeException("noneDB: the store record in {$this->dbDir} is missing; see repairStore()", \noneDB::FORMAT_DAMAGED);
            }
        }
        return $this->unsupportedFormat($foreign);
    }




    public function storeExists()
    {
        return isset($this->storeState[$this->dbDir][$this->keyCheck()]);
    }

    private function unsupportedFormat(array $foreign)
    {
        $shown = array_slice($foreign, 0, 5);
        return new \RuntimeException(
            "noneDB: {$this->dbDir} contains files that are not noneDB 4 objects ("
            . implode(', ', $shown) . (count($foreign) > 5 ? ', ...' : '') . "): no database is created or answered as missing while they are there (docs/STORAGE_FORMAT.md §3.4)",
            \noneDB::UNSUPPORTED_FORMAT
        );
    }

    public static function uuid4()
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
}
namespace noneDB\Internal\Storage {

use function array_intersect_key, array_keys, array_values, count, max;




final class Writer
{

    private $k;

    private $rt;

    private $autoCreateDB;
    private $shardingEnabled;
    private $checkpoints;
    private $compaction;
    private $db;
    private $findFilter;
    private $layoutSwitch;
    private $records;
    private $rules;
    private $scope;
    private $segments;
    private $shardMeta;
    private $shardRouter;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->checkpoints, $this->compaction, $this->db, $this->findFilter, $this->layoutSwitch, $this->records, $this->rules, $this->scope, $this->segments, $this->shardMeta, $this->shardRouter);
    }





    public function bind(): void
    {
        $k = $this->k;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->shardingEnabled = &$k->shardingEnabled;
    }




    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }




    public function unbind(): void
    {
        $this->checkpoints = null;
        $this->compaction = null;
        $this->db = null;
        $this->findFilter = null;
        $this->layoutSwitch = null;
        $this->records = null;
        $this->rules = null;
        $this->scope = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->shardRouter = null;
        $this->k = null;
        $this->rt = null;
    }












    public function insertRecords($dbname, array $items, $startKey = null)
    {
        if ($startKey === null && $this->segments->has($dbname, Segments::RULES)) {

            $this->rules->checkWrite($dbname, [], array_values($items), true);
        }
        if (!$this->segments->dbExists($dbname)) {
            if (!$this->autoCreateDB) {
                return ["n" => 0, "error" => "Database does not exist"];
            }
            $this->db->createDBUnlocked($dbname);
        }



        $keyed = null;
        $endKey = null;
        if ($startKey !== null) {
            $keyed = [];
            foreach (array_values($items) as $i => $item) {
                $keyed[(int)$startKey + $i] = $item;
            }
            $endKey = (int)$startKey + count($items);
            foreach (array_keys($this->findFilter->selectRecords($dbname, ['key' => array_keys($keyed)])) as $existing) {
                unset($keyed[$existing]);
            }
        }

        if ($this->segments->isSharded($dbname)) {
            $keys = $this->shardRouter->insertShardedRecords($dbname, $items, $keyed, $endKey);
            return $keyed !== null ? ["n" => count($items)] : ["n" => count($items), "keys" => $keys];
        }

        $index = $this->checkpoints->writableSegmentIndex($dbname, null);
        if ($index === null) {
            $this->records->createJsonlDatabase($dbname, null);
            $index = $this->checkpoints->writableSegmentIndex($dbname, null);
        }

        if ($keyed !== null) {
            $records = $keyed;
            $index['n'] = max((int)$index['n'], $endKey);
        } else {
            $records = [];
            foreach ($items as $item) {
                $records[(int)$index['n']] = $item;
                $index['n']++;
            }
        }
        $this->records->appendSegmentRecords($dbname, null, $index, $records);
        $this->checkpoints->storeSegmentIndex($dbname, null, $index);

        if ($this->shardingEnabled && $index['n'] >= $this->segments->shardSizeOf($dbname)) {

            $this->scope->runIndependent($dbname, 'convertToSharded', function () use ($dbname) {
                return $this->layoutSwitch->convertToSharded($dbname);
            });
        }
        return $keyed !== null ? ["n" => count($items)] : ["n" => count($items), "keys" => array_keys($records)];
    }






    public function updateSegmentRecords($dbname, $shardId, array $newRecords, array $oldRecords)
    {
        if (empty($newRecords)) {
            return 0;
        }
        $index = $this->checkpoints->writableSegmentIndex($dbname, $shardId);
        foreach (array_keys($newRecords) as $key) {
            if (!KeyIndex::has($index, $key)) {
                unset($newRecords[$key]);
            }
        }
        if (empty($newRecords)) {
            $this->checkpoints->releaseSegmentIndex($dbname, $shardId, $index);
            return 0;
        }
        if ($this->segments->has($dbname, Segments::RULES)) {


            $this->checkpoints->releaseSegmentIndex($dbname, $shardId, $index);
            $index = null;
            $this->rules->checkWrite($dbname, $oldRecords, $newRecords, false);
            $index = $this->checkpoints->writableSegmentIndex($dbname, $shardId);
        }
        $this->records->appendSegmentRecords($dbname, $shardId, $index, $newRecords);
        $this->checkpoints->storeSegmentIndex($dbname, $shardId, $index);
        $this->compaction->deferCompaction($dbname, $shardId, $index);
        return count($newRecords);
    }





    public function deleteSegmentRecords($dbname, $shardId, array $oldRecords)
    {
        if (empty($oldRecords)) {
            return 0;
        }
        if ($this->segments->has($dbname, Segments::RULES)) {
            $this->rules->rulesOf($dbname);
        }
        $index = $this->checkpoints->writableSegmentIndex($dbname, $shardId);
        if ($index['kb'] === '') {
            $oldRecords = array_intersect_key($oldRecords, $index['p']);
        } else {
            foreach (array_keys($oldRecords) as $key) {
                if (!KeyIndex::has($index, $key)) {
                    unset($oldRecords[$key]);
                }
            }
        }
        if (empty($oldRecords)) {
            $this->checkpoints->releaseSegmentIndex($dbname, $shardId, $index);
            return 0;
        }
        $keys = array_keys($oldRecords);
        $this->records->appendTombstones($dbname, $shardId, $index, $keys);
        $this->checkpoints->storeSegmentIndex($dbname, $shardId, $index);

        if ($shardId !== null) {
            $meta = $this->shardMeta->getCachedMeta($dbname, true);
            foreach ($meta['shards'] as $i => $shard) {
                if ((int)$shard['id'] === $shardId) {
                    $this->scope->noteDeletedCounters($dbname, $shardId, $shard['deleted'], $meta['deletedCount'] ?? 0);
                    $meta['shards'][$i]['count'] = max(0, $meta['shards'][$i]['count'] - count($keys));
                    $meta['shards'][$i]['deleted'] += count($keys);
                }
            }
            $meta['totalRecords'] = max(0, (int)$meta['totalRecords'] - count($keys));
            $meta['deletedCount'] = (int)($meta['deletedCount'] ?? 0) + count($keys);
            $this->shardMeta->writeMeta($dbname, $meta);
        }

        $this->compaction->deferCompaction($dbname, $shardId, $index);
        return count($keys);
    }
}
}
namespace {
class noneDB {
    /** This library's version */
    public const VERSION = '4.1.0';
    /** The storage format it reads and writes (docs/STORAGE_FORMAT.md) */
    public const STORAGE_FORMAT = 4;

    // Exception codes (RuntimeException::getCode(), docs/STORAGE_FORMAT.md §11, docs/DURABILITY.md §2)
    /** A write failed after its commit point, or undoing it failed: the outcome is unknown; read the state again (the next access recovers) */
    public const OUTCOME_UNKNOWN = 3301;
    /** The database lock could not be taken within lockTimeout, or was lost */
    public const LOCK_FAILED = 3302;
    /** dbDir holds entries that are not noneDB 4 objects: no database is created or answered as missing while they are there */
    public const UNSUPPORTED_FORMAT = 3304;
    /** A store record, FORMAT, CURRENT or generation is damaged and can't be repaired with proof */
    public const FORMAT_DAMAGED = 3305;
    /** 'durability' => 'durable' on a platform that can't provide it (only Linux can) */
    public const UNSUPPORTED_DURABILITY = 3306;
    /** A sync durable mode requires failed before the commit point: the write was rolled back */
    public const DURABILITY_FAILED = 3307;
    /** The configured secretKey is not registered for the store */
    public const KEY_NOT_REGISTERED = 3308;
    /** A key maintenance of the store is running or was interrupted (run it again) */
    public const MAINTENANCE_IN_PROGRESS = 3309;
    /** restore() refused the backup (incomplete or damaged, of another database without force, another shard size): nothing was changed */
    public const RESTORE_REFUSED = 3310;
    /** A key maintenance found a database in use: nothing was changed */
    public const MAINTENANCE_BUSY = 3311;
    /** A write the data or the database's rules refuse (findOneAndUpdate(), findOneAndDelete(); the other writes
     *  return the reason in "error"): nothing was changed */
    public const WRITE_REJECTED = 3312;

    /** @var int key of this instance's kernel in Kernel::$instances */
    private $id;

    /**
     * @param array|null $config Settings (docs/CONFIGURATION.md), merged over a .nonedb file when one is found; null:
     *                           the file alone (or dev mode)
     * @throws \InvalidArgumentException for an invalid setting or secretKey
     * @throws \RuntimeException UNSUPPORTED_DURABILITY for 'durable' where it can't be provided
     */
    public function __construct($config = null)
    {
        $kernel = new \noneDB\Internal\Core\Kernel($config);
        $this->id = spl_object_id($this);
        \noneDB\Internal\Core\Kernel::$instances[$this->id] = $kernel;
    }

    /** The main settings for var_dump() and print_r(), the secret masked */
    public function __debugInfo()
    {
        $kernel = \noneDB\Internal\Core\Kernel::$instances[$this->id] ?? null;
        return $kernel === null ? [] : $kernel->config->debugInfo();
    }

    /**
     * Instances hold a secret and open resources; they can't be serialized
     * @throws \LogicException
     */
    public function __serialize(): array
    {
        throw new \LogicException('noneDB instances cannot be serialized');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('noneDB instances cannot be unserialized');
    }

    public function __clone()
    {
        $source = \noneDB\Internal\Core\Kernel::$instances[$this->id];
        $this->id = spl_object_id($this);
        \noneDB\Internal\Core\Kernel::$instances[$this->id] = $source->cloneKernel();
    }

    public function __destruct()
    {
        $kernel = \noneDB\Internal\Core\Kernel::$instances[$this->id] ?? null;
        if ($kernel !== null) {
            unset(\noneDB\Internal\Core\Kernel::$instances[$this->id]);
            $kernel->config->destroyed();
            $kernel->release();
        }
    }

    // ==========================================
    // QUERY BUILDER (FLUENT INTERFACE)
    // ==========================================

    /**
     * Create a new query builder for fluent interface
     * @param string $dbname
     * @return noneDBQuery
     */
    public function query(string $dbname): noneDBQuery
    {
        return new noneDBQuery($this, \noneDB\Internal\Core\Kernel::$instances[$this->id]->layout->normalizeDbName($dbname));
    }

    /**
     * Check if config file exists
     * @return bool
     */
    public static function configExists(): bool
    {
        return \noneDB\Internal\Config\Configuration::configExists();
    }


    /**
     * Get the config file template path
     * @return string|null
     */
    public static function getConfigTemplate(): ?string
    {
        return \noneDB\Internal\Config\Configuration::getConfigTemplate();
    }


    /**
     * Clear config cache (useful for testing)
     * @return void
     */
    public static function clearConfigCache(): void
    {
        \noneDB\Internal\Config\Configuration::clearConfigCache();
    }


    /**
     * True when development mode is enabled (NONEDB_DEV_MODE constant or environment variable)
     * @return bool
     */
    public static function isDevMode(): bool
    {
        return \noneDB\Internal\Config\Configuration::isDevMode();
    }


    /**
     * Set development mode programmatically
     * Useful for testing or when env vars are not available
     * @param bool $enabled
     * @return void
     */
    public static function setDevMode(bool $enabled): void
    {
        \noneDB\Internal\Config\Configuration::setDevMode($enabled);
    }


    /**
     * Clear all static caches (useful for testing or memory management)
     * @return void
     */
    public static function clearStaticCache()
    {
        \noneDB\Internal\Cache\CacheManager::clearStaticCache();
    }


    /**
     * Disable static caching (each instance uses its own cache)
     * @return void
     */
    public static function disableStaticCache()
    {
        \noneDB\Internal\Cache\CacheManager::disableStaticCache();
    }


    /**
     * Enable static caching (default)
     * @return void
     */
    public static function enableStaticCache()
    {
        \noneDB\Internal\Cache\CacheManager::enableStaticCache();
    }


    /**
     * Durability of this instance and of the last write operation of the process (docs/DURABILITY.md §6):
     * - mode: 'performance' or 'durable'
     * - platform: ['os', 'durableSupported', 'notes']
     * - lastOperation: null before the first write, else ['op', 'db', 'outcome' => 'committed'|'rolled_back'|'unknown',
     *   'required' => syncs the mode needed, 'completed' => syncs that succeeded, 'reason' => ?string]
     * - lastSyncError: null or ['path' (relative to dbDir), 'op' => 'file'|'dir', 'time']
     * - syncs: ['file', 'dir', 'failed'] counters of the process
     * @return array
     */
    public function getDurability(): array
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->sync->getDurability();
    }

    // ==========================================
    // PUBLIC INDEX API
    // ==========================================

    /**
     * Make the key indexes (.kix checkpoints) of a database again from its data files, then its field and
     * spatial indexes where they changed.
     * Normal operation never needs this; it is a recovery tool after files were copied or restored by hand.
     * @param string $dbname
     * @return array ['success' => bool, 'totalRecords' => int, 'time' => string]
     */
    public function rebuildIndex($dbname)
    {
        \noneDB\Internal\Core\Transaction::refuse('rebuildIndex');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->db->rebuildIndex($dbname);
    }


    /**
     * Get index information for a database
     * @param string $dbname
     * @return array|null
     */
    public function getIndexInfo($dbname)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->db->getIndexInfo($dbname);
    }


    /**
     * Check a database against its own data, read-only: every line of every data file is
     * decoded; the key index, field indexes, spatial indexes and shard meta are compared with what the
     * data says. Nothing is written, repaired, flushed or recovered (rebuildIndex() repairs).
     * @param string $dbname
     * @return array ['ok' => bool, 'segments', 'lines', 'records', 'badLines' => [[segment, offset, length]],
     *               'tornTail', 'indexMismatches', 'bufferedRecords', 'pendingRecovery', 'quarantineFiles',
     *               'recoveryLog' => last entries, 'rules' => ['ok', 'file', 'violations']]; 'ok' is false
     *               too when the rules file can't be read or a record breaks a rule (docs/API.md)
     */
    public function checkIntegrity($dbname)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->integrity->checkIntegrity($dbname);
    }


    /**
     * Cheap counters of the process and, for a database, its metadata (docs/OPERATIONS.md §1): index cache
     * hits, misses and evictions, index pages read, checkpoints, compactions, lock waits, recovery events,
     * durability, the last checkIntegrity(); a database's counters, sizes and state. Nothing is scanned or written.
     * @return array ['process' => [...]] (+ 'database' => [...] for $dbname)
     */
    public function getMetrics(?string $dbname = null): array
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->metrics->getMetrics($dbname);
    }


    /**
     * Recovery log of a database: what crash recovery and maintenance did to its files, oldest first. Every
     * entry has "t" (time) and "action" (docs/API.md "getRecoveryLog()" lists them). What reads of this
     * process found and no write session logged yet is included with "persisted" => false (reads never write).
     * @param string $dbname
     * @param int $limit Newest entries to return
     * @return array
     */
    public function getRecoveryLog($dbname, $limit = 100)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->recoveryLog->getRecoveryLog($dbname, $limit);
    }


    /**
     * True when the database exists. With autoCreateDB a missing database is created; without it nothing is
     * created and the answer is false.
     * @param string $dbname
     * @return bool
     * @throws \InvalidArgumentException for names with characters outside [A-Za-z0-9' -]
     */
    public function checkDB($dbname = null)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->db->checkDB($dbname);
    }


    /**
     * Create a database (STORAGE_FORMAT.md §8.1)
     * @param string $dbname
     * @return bool True if created, false if it already existed
     */
    public function createDB($dbname)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->db->createDB($dbname);
    }


    /**
     * Delete a database (STORAGE_FORMAT.md §8.2): every file but its lock file
     * @param string $dbname
     * @return array ['success' => bool, 'files' => int deleted file count]
     */
    public function dropDB($dbname)
    {
        \noneDB\Internal\Core\Transaction::refuse('dropDB');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->db->dropDB($dbname);
    }


    /**
     * The databases of this key: their names, sorted (false); the same with each one's information (true); or
     * one database's information, false when it doesn't exist (its name)
     * @param bool|string $info
     * @return array|false
     */
    public function getDBs($info = false)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->db->getDBs($info);
    }


    /**
     * The first $limit records of a list of records (a result of find())
     * @param array $array
     * @param int $limit At least 1
     * @return array|false False for invalid arguments
     */
    public function limit($array, $limit = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->db->limit($array, $limit);
    }

    /**
     * The records matching the filters, in key order (a "key" filter: in its order)
     * @param string $dbname
     * @param mixed $filters 0/null/[] for all records, or an array of field => value (strict ===);
     *                       a "key" entry selects by record key (int or list of ints)
     * @return array|false False when the database doesn't exist and autoCreateDB is off, or for invalid filters
     */
    public function find($dbname, $filters = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->crud->find($dbname, $filters);
    }


    /**
     * Insert one record or a list of records: each gets the next key
     * @param string $dbname
     * @param array $data One record, or a list of records
     * @return array ['n' => inserted count, 'keys' => their keys, ascending] (written through the write buffer: ['n'
     *               => inserted count], the keys are given at the flush) or ['n' => 0, 'error' => message]
     */
    public function insert($dbname, $data)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->crud->insert($dbname, $data);
    }


    /**
     * Delete the records matching the filters
     * @param string $dbname
     * @param array $data Filters (same rules as find); [] deletes every record
     * @return array ['n' => deleted count]
     */
    public function delete($dbname, $data)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->crud->delete($dbname, $data);
    }


    /**
     * Change the records matching a filter with update operators, selected and written in one atomic step:
     * set, unset, rename, inc, mul, min, max, push, addToSet, pull, pop (docs/API.md). With ['upsert' => true] a
     * record is inserted when none matches (the filter's equality fields, setOnInsert, then the operators).
     * @param string $dbname
     * @param array $data [filter, ['set' => [field => value, ...], 'inc' => [field => amount], ...]]
     * @param array $options ['upsert' => bool]
     * @return array ['n' => matching records] (+ 'upserted' => the new record's key), or ['n' => 0, 'error' => message]
     *               and nothing changed
     */
    public function update($dbname, $data, $options = [])
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->crud->update($dbname, $data, $options);
    }

    /**
     * Several writes of one database as one operation, in order, each seeing the ones before it; every entry is
     * checked first, and a refused entry undoes them all (docs/API.md)
     * @param string $dbname
     * @param array $ops list of ['insert', $data] | ['update', $filter, $operators, $options = []] | ['delete', $filter]
     * @return array ['results' => [the result of each entry]] or ['results' => [], 'error' => message, 'op' => index]
     */
    public function bulkWrite($dbname, $ops)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->crud->bulkWrite($dbname, $ops);
    }

    /**
     * Run $fn($this) with every database of $databases locked exclusively: what it writes to them is committed
     * together or not at all, also when the process is killed (docs/API.md "Transactions"). A write of records that
     * is refused inside throws WRITE_REJECTED, and after a write that failed the transaction can only be rolled back.
     * @param string[] $databases The databases the callback reads and writes: at least one, none twice
     * @param callable $fn function (noneDB $db): mixed
     * @return mixed What $fn returns
     * @throws \InvalidArgumentException for the list of names (nothing was locked)
     * @throws \LogicException inside another transaction, or while the process holds a database lock
     * @throws \Throwable What $fn threw, or the first failure of a write inside it: everything was undone
     */
    public function transaction(array $databases, callable $fn)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->transaction->run($this, $databases, $fn);
    }

    /**
     * Replace the rules of a database: unique fields, a schema, a TTL (docs/API.md "Rules"). Every write is checked
     * against them; the records already there must keep them, or nothing changes. [] removes every rule.
     * @param string $dbname
     * @param array $rules ['unique' => [fields], 'ttl' => ['field' => f, 'seconds' => n] | null, 'schema' => [...] | null]
     * @return array ['ok' => true] or ['ok' => false, 'error' => message, 'violations' => count, 'keys' => up to 10 keys]
     * @throws \InvalidArgumentException for invalid rules
     */
    public function setRules($dbname, $rules)
    {
        \noneDB\Internal\Core\Transaction::refuse('setRules');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->rules->setRules($dbname, $rules);
    }

    /**
     * The rules of a database (none: ['unique' => [], 'ttl' => null, 'schema' => null])
     * @param string $dbname
     * @return array
     * @throws \RuntimeException FORMAT_DAMAGED when the rules file is damaged, UNSUPPORTED_FORMAT for a newer one
     */
    public function getRules($dbname)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->rules->getRules($dbname);
    }

    /**
     * Delete the records of a database whose TTL has run out (its rules' ttl: field + seconds <= now)
     * @param string $dbname
     * @return array ['n' => deleted]
     */
    public function purgeExpired($dbname)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->ttl->purgeExpired($dbname);
    }

    /**
     * Add an amount to a field of the records matching a filter, atomically (update() with 'inc')
     * @param string $dbname
     * @param array $filter
     * @param string $field
     * @param int|float $by
     * @return array As update()
     */
    public function increment($dbname, $filter, $field, $by = 1)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->crud->increment($dbname, $filter, $field, $by, false);
    }

    /**
     * Subtract an amount from a field of the records matching a filter, atomically
     * @param string $dbname
     * @param array $filter
     * @param string $field
     * @param int|float $by
     * @return array As update()
     */
    public function decrement($dbname, $filter, $field, $by = 1)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->crud->increment($dbname, $filter, $field, $by, true);
    }

    // ==========================================
    // QUERY METHODS
    // ==========================================

    /**
     * Get unique values for a field
     * @param string $dbname
     * @param string $field
     * @return array|false
     */
    public function distinct($dbname, $field)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->queryMethods->distinct($dbname, $field);
    }


    /**
     * Sort array by field
     * @param array $array Result from find()
     * @param string $field Field to sort by
     * @param string $order 'asc' or 'desc'
     * @return array|false
     */
    public function sort($array, $field, $order = 'asc')
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->queryMethods->sort($array, $field, $order);
    }


    /**
     * Count records matching filter
     * @param string $dbname
     * @param mixed $filter
     * @return int
     */
    public function count($dbname, $filter = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->queryMethods->count($dbname, $filter);
    }


    /**
     * Pattern matching search (LIKE)
     * @param string $dbname
     * @param string $field
     * @param string $pattern Use ^ for starts with, $ for ends with
     * @return array|false
     */
    public function like($dbname, $field, $pattern)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->queryMethods->like($dbname, $field, $pattern);
    }

    // ==========================================
    // AGGREGATION METHODS
    // ==========================================

    /**
     * Sum of the numbers of a field: an int while every number is an int and the sum fits, else a float
     * (compensated: ten times 0.1 is 1.0); 0 when there is none
     * @param string $dbname
     * @param string $field
     * @param mixed $filter
     * @return float|int
     */
    public function sum($dbname, $field, $filter = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->aggregation->sum($dbname, $field, $filter);
    }


    /**
     * Mean of the numbers of a field (0.0 when there is none)
     * @param string $dbname
     * @param string $field
     * @param mixed $filter
     * @return float
     */
    public function avg($dbname, $field, $filter = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->aggregation->avg($dbname, $field, $filter);
    }


    /**
     * Get minimum value of a field
     * @param string $dbname
     * @param string $field
     * @param mixed $filter
     * @return mixed|null
     */
    public function min($dbname, $field, $filter = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->aggregation->min($dbname, $field, $filter);
    }


    /**
     * Get maximum value of a field
     * @param string $dbname
     * @param string $field
     * @param mixed $filter
     * @return mixed|null
     */
    public function max($dbname, $field, $filter = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->aggregation->max($dbname, $field, $filter);
    }

    // ==========================================
    // UTILITY METHODS
    // ==========================================

    /**
     * Get first matching record
     * @param string $dbname
     * @param mixed $filter
     * @return array|null
     */
    public function first($dbname, $filter = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->utility->first($dbname, $filter);
    }


    /**
     * Get last matching record
     * @param string $dbname
     * @param mixed $filter
     * @return array|null
     */
    public function last($dbname, $filter = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->utility->last($dbname, $filter);
    }


    /**
     * Check if records exist matching filter
     * @param string $dbname
     * @param mixed $filter
     * @return bool
     */
    public function exists($dbname, $filter)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->utility->exists($dbname, $filter);
    }


    /**
     * Range query (min <= value <= max)
     * @param string $dbname
     * @param string $field
     * @param mixed $min
     * @param mixed $max
     * @param mixed $filter Additional filter
     * @return array|false
     */
    public function between($dbname, $field, $min, $max, $filter = 0)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->utility->between($dbname, $field, $min, $max, $filter);
    }

    // ==========================================
    // SHARDING PUBLIC METHODS
    // ==========================================

    /**
     * Get sharding information for a database
     * @param string $dbname
     * @return array|false
     */
    public function getShardInfo($dbname)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->shardInfo->getShardInfo($dbname);
    }

    // ==========================================
    // FIELD INDEX PUBLIC API
    // ==========================================

    /**
     * Create an index on a field for faster equality lookups (find / where with field => value)
     * @param string $dbname Database name
     * @param string $field Field name (any name except "key")
     * @return array ['success' => bool, 'indexed' => int, 'error' => ?string] (+ 'shards' => int when sharded)
     */
    public function createFieldIndex($dbname, $field)
    {
        \noneDB\Internal\Core\Transaction::refuse('createFieldIndex');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->fieldIndexApi->createFieldIndex($dbname, $field);
    }


    /**
     * Drop a field index
     * @param string $dbname Database name
     * @param string $field Field name
     * @return array ['success' => bool, 'error' => string|null]
     */
    public function dropFieldIndex($dbname, $field)
    {
        \noneDB\Internal\Core\Transaction::refuse('dropFieldIndex');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->fieldIndexApi->dropFieldIndex($dbname, $field);
    }


    /**
     * Check if a field has an index
     * @param string $dbname Database name
     * @param string $field Field name
     * @return bool
     */
    public function hasFieldIndex($dbname, $field)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->fieldIndexApi->hasFieldIndex($dbname, $field);
    }


    /**
     * Get list of field indexes for a database
     * @param string $dbname Database name
     * @return array ['fields' => array, 'sharded' => bool]
     */
    public function getFieldIndexes($dbname)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->fieldIndexApi->getFieldIndexes($dbname);
    }


    /**
     * Rebuild a field index
     * @param string $dbname Database name
     * @param string $field Field name
     * @return array Result from createFieldIndex
     */
    public function rebuildFieldIndex($dbname, $field)
    {
        \noneDB\Internal\Core\Transaction::refuse('rebuildFieldIndex');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->fieldIndexApi->rebuildFieldIndex($dbname, $field);
    }


    /**
     * Get keys matching a field value using field index
     * Returns null if no index exists (caller should fall back to scan)
     * @param string $dbname Database name
     * @param string $field Field name
     * @param mixed $value Value to match
     * @param int|null $shardId Shard ID for sharded databases (null = all shards)
     * @return array|null Array of matching keys, or null if no index
     */
    public function getKeysFromFieldIndex($dbname, $field, $value, $shardId = null)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->fieldIndexApi->getKeysFromFieldIndex($dbname, $field, $value, $shardId);
    }

    // ==========================================
    // SPATIAL INDEX - GEOJSON SUPPORT
    // ==========================================

    /**
     * Validate a GeoJSON geometry object
     * Supports: Point, LineString, Polygon, MultiPoint, MultiLineString, MultiPolygon, GeometryCollection
     *
     * @param array $geometry GeoJSON geometry object
     * @return array ['valid' => bool, 'error' => ?string, 'type' => ?string]
     */
    public function validateGeoJSON($geometry): array
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->geoJson->validateGeoJSON($geometry);
    }


    /**
     * Calculate Haversine distance between two points (in meters). Not memoized: a key for two points costs
     * more than the formula
     * @param float $lon1 Longitude of point 1
     * @param float $lat1 Latitude of point 1
     * @param float $lon2 Longitude of point 2
     * @param float $lat2 Latitude of point 2
     * @return float Distance in meters
     */
    public function haversineDistance(float $lon1, float $lat1, float $lon2, float $lat2): float
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->geometry->haversineDistance($lon1, $lat1, $lon2, $lat2);
    }


    /**
     * Check if a spatial index exists
     * @param string $dbname Database name
     * @param string $field Field name
     * @param int|null $shardId Shard ID
     * @return bool
     */
    public function hasSpatialIndex(string $dbname, string $field, ?int $shardId = null): bool
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->rtree->hasSpatialIndex($dbname, $field, $shardId);
    }

    // ==========================================
    // SPATIAL INDEX - PUBLIC API
    // ==========================================

    /**
     * Create a spatial index on a GeoJSON field
     * @param string $dbname Database name
     * @param string $field Field name containing GeoJSON
     * @param array $options Options ['nodeSize' => 32]
     * @return array ['success' => bool, 'indexed' => int, 'error' => ?string]
     */
    public function createSpatialIndex(string $dbname, string $field, array $options = []): array
    {
        \noneDB\Internal\Core\Transaction::refuse('createSpatialIndex');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->spatialIndexApi->createSpatialIndex($dbname, $field, $options);
    }


    /**
     * Drop a spatial index
     * @param string $dbname Database name
     * @param string $field Field name
     * @return array ['success' => bool, 'error' => ?string]
     */
    public function dropSpatialIndex(string $dbname, string $field): array
    {
        \noneDB\Internal\Core\Transaction::refuse('dropSpatialIndex');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->spatialIndexApi->dropSpatialIndex($dbname, $field);
    }


    /**
     * Get list of spatial indexes for a database
     * @param string $dbname Database name
     * @return array List of indexed field names
     */
    public function getSpatialIndexes(string $dbname): array
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->spatialIndexApi->getSpatialIndexes($dbname);
    }


    /**
     * Rebuild a spatial index
     * @param string $dbname Database name
     * @param string $field Field name
     * @return array Result from createSpatialIndex
     */
    public function rebuildSpatialIndex(string $dbname, string $field): array
    {
        \noneDB\Internal\Core\Transaction::refuse('rebuildSpatialIndex');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->spatialIndexApi->rebuildSpatialIndex($dbname, $field);
    }


    /**
     * Find records within a distance from a point (distance to the nearest point of the geometry)
     * @param string $dbname Database name
     * @param string $field GeoJSON field name
     * @param float $lon Center longitude
     * @param float $lat Center latitude
     * @param float $distanceMeters Distance in meters
     * @param array $options ['includeDistance' => false]
     * @return array Matching records (sorted by distance, with _distance in meters if includeDistance=true)
     */
    public function withinDistance(string $dbname, string $field, float $lon, float $lat, float $distanceMeters, array $options = []): array
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->spatialQueries->withinDistance($dbname, $field, $lon, $lat, $distanceMeters, $options);
    }


    /**
     * Find records within a bounding box (geometries whose bounding box overlaps it).
     * minLon > maxLon means the box crosses the antimeridian.
     * @return array Matching records
     */
    public function withinBBox(string $dbname, string $field, float $minLon, float $minLat, float $maxLon, float $maxLat): array
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->spatialQueries->withinBBox($dbname, $field, $minLon, $minLat, $maxLon, $maxLat);
    }


    /**
     * Find K nearest records to a point
     * @param string $dbname Database name
     * @param string $field GeoJSON field name
     * @param float $lon Center longitude
     * @param float $lat Center latitude
     * @param int $k Number of nearest records
     * @param array $options ['maxDistance' => null (meters), 'includeDistance' => true]
     * @return array Up to k records sorted by distance (fewer when maxDistance cuts them off)
     */
    public function nearest(string $dbname, string $field, float $lon, float $lat, int $k, array $options = []): array
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->spatialQueries->nearest($dbname, $field, $lon, $lat, $k, $options);
    }


    /**
     * Find records whose geometry lies within a Polygon or MultiPolygon (holes excluded)
     * @param string $dbname Database name
     * @param string $field GeoJSON field name
     * @param array $polygon GeoJSON Polygon or MultiPolygon geometry
     * @return array Matching records
     */
    public function withinPolygon(string $dbname, string $field, array $polygon): array
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->spatialQueries->withinPolygon($dbname, $field, $polygon);
    }

    // ==========================================
    // WRITE BUFFER PUBLIC API
    // ==========================================

    /**
     * Manually flush buffer for a database
     * @param string $dbname
     * @return array ['success' => bool, 'flushed' => int, 'error' => string|null]
     */
    public function flush($dbname)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->flush($dbname);
    }


    /**
     * Flush the write buffers of every database (of this secretKey) in dbDir
     * @return array ['databases' => int, 'flushed' => int]
     */
    public function flushAllBuffers()
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->flushAllBuffers();
    }


    /**
     * Get buffer information for a database
     * @param string $dbname
     * @return array
     */
    public function getBufferInfo($dbname)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->getBufferInfo($dbname);
    }


    /**
     * Enable or disable write buffering
     * @param bool $enable
     */
    public function enableBuffering($enable = true)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->enableBuffering($enable);
    }


    /**
     * Check if buffering is enabled
     * @return bool
     */
    public function isBufferingEnabled()
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->isBufferingEnabled();
    }


    /**
     * Set buffer size limit (in bytes)
     * @param int $bytes
     */
    public function setBufferSizeLimit($bytes)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->setBufferSizeLimit($bytes);
    }


    /**
     * Set buffer flush interval (in seconds)
     * @param int $seconds 0 to disable time-based flush
     */
    public function setBufferFlushInterval($seconds)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->setBufferFlushInterval($seconds);
    }


    /**
     * Set buffer count limit
     * @param int $count
     */
    public function setBufferCountLimit($count)
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->setBufferCountLimit($count);
    }


    /**
     * Compact a database: drop old record versions and deleted records from the data files.
     * Keys are preserved (sharded and non-sharded alike); indexes stay valid.
     * @param string $dbname
     * @return array ['success' => bool, 'freedSlots' => int, 'totalRecords' => int, 'sharded' => bool]
     */
    public function compact($dbname)
    {
        \noneDB\Internal\Core\Transaction::refuse('compact');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->compact($dbname);
    }

    /**
     * Switch a database of the single layout to the sharded layout (STORAGE_FORMAT.md §5.2). A database
     * switches by itself once it has assigned shardSize keys (shardingEnabled)
     * @param string $dbname
     * @return array ["success" => bool, "status" => string]
     */
    public function convertToSharded($dbname)
    {
        \noneDB\Internal\Core\Transaction::refuse('convertToSharded');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->convertToSharded($dbname);
    }


    /**
     * Check if sharding is enabled
     * @return bool
     */
    public function isShardingEnabled()
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->isShardingEnabled();
    }


    /**
     * Get current shard size setting
     * @return int
     */
    public function getShardSize()
    {
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->maintenance->getShardSize();
    }

    // ==========================================
    // BACKUP AND RESTORE (docs/STORAGE_FORMAT.md §10)
    // ==========================================

    /**
     * Copy a database, as it is at one moment, into $dir: a directory outside dbDir that doesn't exist or is
     * empty (0700, files 0600). Its manifest.json is written last; store.json is the STORE record. Writers of
     * the database wait while it runs, key maintenance fails with MAINTENANCE_BUSY; nothing of the database is
     * written (the buffer is copied, not flushed).
     * @return array ['database', 'dir', 'databaseId', 'generation', 'nextKey', 'records', 'bufferedRecords', 'files', 'bytes']
     * @throws \InvalidArgumentException $dir inside dbDir or not empty
     * @throws \RuntimeException the database does not exist; MAINTENANCE_IN_PROGRESS, KEY_NOT_REGISTERED, LOCK_FAILED
     */
    public function backup(string $dbname, string $dir): array
    {
        \noneDB\Internal\Core\Transaction::refuse('backup');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->backupRestore->backup($dbname, $dir);
    }


    /**
     * Make the backup in $dir the content of database $dbname, with one commit: the database opens as it was
     * or as restored after any crash. A backup of another database is refused unless ['force' => true], which
     * loads it under this database's identity. Keys never go back: new records get keys above every key the
     * database handed out. Also the way out of FORMAT_DAMAGED: the damaged generations are kept.
     * @return array ['database', 'generation', 'nextKey', 'records', 'bufferedRecords', 'target' => 'present'|'absent'|'damaged', 'foreign' => bool]
     * @throws \RuntimeException RESTORE_REFUSED (nothing changed), LOCK_FAILED, MAINTENANCE_IN_PROGRESS
     */
    public function restore(string $dir, string $dbname, array $options = []): array
    {
        \noneDB\Internal\Core\Transaction::refuse('restore');
        return \noneDB\Internal\Core\Kernel::$instances[$this->id]->backupRestore->restore($dir, $dbname, $options);
    }

    // ==========================================
    // KEY MAINTENANCE (docs/STORAGE_FORMAT.md §9)
    // ==========================================
    //
    // Every operation follows the maintenance order: STORE.LOCK (exclusive, non-blocking), then every
    // target database's LOCK (non-blocking; one busy lock: nothing written, MAINTENANCE_BUSY), then the
    // journal .nonedb-maintenance/journal.json, then "m" and a new epoch in every target's state record.
    // The logical commit point is the journal in state COMMITTED with the complete target STORE record;
    // the STORE copies, clearing "m" and closing the journal follow and are repeated by a re-run.

    /**
     * Rotate the secret key of every database in $dbDir that belongs to $oldKey: their directories are
     * renamed to the new key's locators (contents unchanged: FORMAT and metadata hold no key) and STORE
     * registers $newKey instead of $oldKey. Application processes must be stopped. Re-running after an
     * interruption finishes the rotation; ['abort' => true] undoes one that did not commit yet.
     * ['durability' => 'durable'] syncs every step as durable mode does (docs/DURABILITY.md).
     * @return array ['success' => bool, 'databases' => string[], 'storeManifest' => array|null, 'error' => ?string, 'code' => ?int]
     */
    public static function migrateKey(string $dbDir, string $oldKey, string $newKey, array $options = []): array
    {
        \noneDB\Internal\Core\Transaction::refuse('migrateKey');
        return \noneDB\Internal\Maintenance\KeyMaintenance::migrateKey($dbDir, $oldKey, $newKey, $options);
    }


    /**
     * Register a further key for the store in $dbDir; $registeredKey must already be registered.
     * ['durability' => 'durable'] syncs every step as durable mode does (docs/DURABILITY.md).
     * @return array ['success' => bool, 'storeManifest' => array|null, 'error' => ?string, 'code' => ?int]
     */
    public static function registerKey(string $dbDir, string $registeredKey, string $newKey, array $options = []): array
    {
        \noneDB\Internal\Core\Transaction::refuse('registerKey');
        return \noneDB\Internal\Maintenance\KeyMaintenance::registerKey($dbDir, $registeredKey, $newKey, $options);
    }


    /**
     * Rebuild a store record whose two copies are both invalid (STORAGE_FORMAT.md §9.4). Every database
     * directory must belong to one of $keys. ['manifest' => path or array]: a verified STORE record (a
     * backup's store.json, a maintenance result's storeManifest) is restored (complete). Without one, only
     * ['confirmManualRebuild' => true] rebuilds the record from $keys (not complete: keys without
     * databases that were registered before are lost).
     * ['durability' => 'durable'] syncs every step as durable mode does (docs/DURABILITY.md).
     * @return array ['success' => bool, 'mode' => 'manifest'|'manual'|null, 'complete' => bool, 'storeManifest' => array|null,
     *               'error' => ?string (lists databases no key owns), 'code' => ?int]
     */
    public static function repairStore(string $dbDir, array $keys, array $options = []): array
    {
        \noneDB\Internal\Core\Transaction::refuse('repairStore');
        return \noneDB\Internal\Maintenance\KeyMaintenance::repairStore($dbDir, $keys, $options);
    }
}

/**
 * Query Builder for noneDB - Fluent Interface
 *
 * Allows method chaining for queries:
 * $db->query("users")->where(["active" => true])->sort("name")->limit(10)->get();
 */
class noneDBQuery {
    private noneDB $db;
    private string $dbname;
    /** @var array[] where() groups; all of them must match (AND) */
    private array $whereFilters = [];
    /** @var array[] orWhere() groups; a record matches if the where groups match OR any orWhere group does */
    private array $orWhereFilters = [];
    private array $whereInFilters = [];
    private array $whereNotInFilters = [];
    /** @var array[] whereNot() groups */
    private array $whereNotFilters = [];
    private array $likeFilters = [];
    private array $notLikeFilters = [];
    private array $betweenFilters = [];
    private array $notBetweenFilters = [];
    private array $selectFields = [];
    private array $exceptFields = [];
    private ?string $groupByField = null;
    private array $havingFilters = [];
    private array $searchFilters = [];
    private array $joinConfigs = [];
    /** @var array[] sort keys in priority order: [['field' => ..., 'order' => 'asc'|'desc'], ...] */
    private array $sortKeys = [];
    private ?int $limitCount = null;
    private int $offsetCount = 0;

    // Spatial query support
    private array $spatialFilters = [];
    private ?array $distanceConfig = null;
    /** @var array|null Statistics of the last scan (explain()) */
    private ?array $lastScan = null;


    /**
     * @param noneDB $db
     * @param string $dbname
     */
    public function __construct(noneDB $db, string $dbname)
    {
        $this->db = $db;
        $this->dbname = $dbname;
    }

    /**
     * The engine of the database instance (looked up, not held: a dump of the query shows no internals)
     */
    private function kernel(): \noneDB\Internal\Core\Kernel
    {
        return \noneDB\Internal\Core\Kernel::of($this->db);
    }

    /**
     * Debug output without the parent instance's internals
     */
    public function __debugInfo()
    {
        return [
            'dbname' => $this->dbname,
            'where' => $this->whereFilters,
            'orWhere' => $this->orWhereFilters,
            'sort' => $this->sortKeys,
            'limit' => $this->limitCount,
            'offset' => $this->offsetCount,
        ];
    }

    // ==========================================
    // FILTER HELPERS
    // ==========================================

    /**
     * Check if a record matches all the other filters (whereNot, whereIn, whereNotIn, like, notLike,
     * between, notBetween, search)
     */
    private function matchesAdvancedFilters(array $record): bool
    {
        foreach ($this->whereNotFilters as $fields) {
            foreach ($fields as $conditions) {
                if (\noneDB\Internal\Query\Matcher::matchesGroup($record, $conditions)) {
                    return false;
                }
            }
        }

        foreach ($this->whereInFilters as $filter) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $filter['field'], $has);
            if (!$has) {
                return false;
            }
            if (!\noneDB\Internal\Query\Matcher::isMember($value, $filter['values'])) {
                return false;
            }
        }

        foreach ($this->whereNotInFilters as $filter) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $filter['field'], $has);
            if ($has && \noneDB\Internal\Query\Matcher::isMember($value, $filter['values'])) {
                return false;
            }
        }

        foreach ($this->likeFilters as $like) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $like['field']);
            if (!is_scalar($value) || is_bool($value)) {
                return false;
            }
            if (!\noneDB\Internal\Query\Values::likeMatch($like['like'], (string)$value)) {
                return false;
            }
        }

        foreach ($this->notLikeFilters as $notLike) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $notLike['field']);
            if (is_scalar($value) && !is_bool($value) && \noneDB\Internal\Query\Values::likeMatch($notLike['like'], (string)$value)) {
                return false;
            }
        }

        foreach ($this->betweenFilters as $between) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $between['field'], $has);
            if (!$has) {
                return false;
            }
            $lo = \noneDB\Internal\Query\Values::compareValues($value, $between['min']);
            $hi = \noneDB\Internal\Query\Values::compareValues($value, $between['max']);
            if ($lo === null || $hi === null || $lo < 0 || $hi > 0) {
                return false;
            }
        }

        foreach ($this->notBetweenFilters as $notBetween) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $notBetween['field'], $has);
            if (!$has) {
                continue;
            }
            $lo = \noneDB\Internal\Query\Values::compareValues($value, $notBetween['min']);
            $hi = \noneDB\Internal\Query\Values::compareValues($value, $notBetween['max']);
            if ($lo !== null && $hi !== null && $lo >= 0 && $hi <= 0) {
                return false;
            }
        }

        foreach ($this->searchFilters as $search) {
            $term = (string)$search['term'];
            if ($term === '') {
                continue;
            }
            $searchFields = empty($search['fields']) ? array_keys($record) : $search['fields'];
            $found = false;
            foreach ($searchFields as $field) {
                if (empty($search['fields']) && ($field === 'key' || $field === '_distance')) {
                    continue;
                } // not content
                $value = \noneDB\Internal\Query\Values::fieldValue($record, $field);
                if (!is_scalar($value) || is_bool($value)) {
                    continue;
                }
                if (\noneDB\Internal\Query\Matcher::containsIgnoreCase((string)$value, $term)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }

        return true;
    }

    private function hasAdvancedFilters(): bool
    {
        return !empty($this->whereNotFilters) || !empty($this->whereInFilters) || !empty($this->whereNotInFilters)
            || !empty($this->likeFilters) || !empty($this->notLikeFilters) || !empty($this->betweenFilters)
            || !empty($this->notBetweenFilters) || !empty($this->searchFilters);
    }

    // ==========================================
    // CHAINABLE METHODS (return $this)
    // ==========================================

    /**
     * Add where filters. Each call adds a group; all groups must match (AND).
     * Values are compared with === or, for arrays like ['$gt' => 10], with operators.
     * @param array $filters
     * @return self
     */
    public function where(array $filters): self
    {
        if (!empty($filters)) {
            foreach ($filters as $value) {
                \noneDB\Internal\Query\Matcher::isOperatorSpec($value); // validates early
            }
            $this->whereFilters[] = $filters;
        }
        return $this;
    }

    /**
     * Add pattern matching filter
     * @param string $field
     * @param string $pattern "^" anchors the start, a trailing "$" the end; everything else is literal
     * @return self
     */
    public function like(string $field, string $pattern): self
    {
        $this->likeFilters[] = ['field' => $field, 'pattern' => $pattern, 'like' => \noneDB\Internal\Query\Matcher::likeSpec($pattern)];
        return $this;
    }

    /**
     * Add range filter (min <= value <= max)
     * @param string $field
     * @param mixed $min
     * @param mixed $max
     * @return self
     */
    public function between(string $field, $min, $max): self
    {
        $this->betweenFilters[] = ['field' => $field, 'min' => $min, 'max' => $max];
        return $this;
    }

    /**
     * Add a sort key. The first call is the primary key; later calls break ties.
     * @param string $field
     * @param string $order 'asc' or 'desc'
     * @return self
     */
    public function sort(string $field, string $order = 'asc'): self
    {
        $this->sortKeys[] = ['field' => $field, 'order' => strtolower($order) === 'desc' ? 'desc' : 'asc'];
        return $this;
    }

    /**
     * Limit results
     * @param int $count
     * @return self
     */
    public function limit(int $count): self
    {
        $this->limitCount = max(0, $count);
        return $this;
    }

    /**
     * Skip first N results (for pagination)
     * @param int $count
     * @return self
     */
    public function offset(int $count): self
    {
        $this->offsetCount = max(0, $count);
        return $this;
    }

    /**
     * Alias for offset() - skip first N results
     * @param int $count
     * @return self
     */
    public function skip(int $count): self
    {
        return $this->offset($count);
    }

    /**
     * Alias for sort()
     * @param string $field
     * @param string $order 'asc' or 'desc'
     * @return self
     */
    public function orderBy(string $field, string $order = 'asc'): self
    {
        return $this->sort($field, $order);
    }

    /**
     * Add an OR group: a record matches if all where() groups match OR any orWhere() group does
     * @param array $filters
     * @return self
     */
    public function orWhere(array $filters): self
    {
        foreach ($filters as $value) {
            \noneDB\Internal\Query\Matcher::isOperatorSpec($value);
        }
        $this->orWhereFilters[] = $filters;
        return $this;
    }

    /**
     * Filter where field value is in given array (strict comparison)
     * @param string $field
     * @param array $values
     * @return self
     */
    public function whereIn(string $field, array $values): self
    {
        $this->whereInFilters[] = ['field' => $field, 'values' => \noneDB\Internal\Query\Matcher::membership(array_values($values)), 'raw' => array_values($values)];
        return $this;
    }

    /**
     * Filter where field value is NOT in given array (strict comparison)
     * @param string $field
     * @param array $values
     * @return self
     */
    public function whereNotIn(string $field, array $values): self
    {
        $this->whereNotInFilters[] = ['field' => $field, 'values' => \noneDB\Internal\Query\Matcher::membership(array_values($values))];
        return $this;
    }

    /**
     * Exclude records where a field equals the value (strict comparison)
     * @param array $filters
     * @return self
     */
    public function whereNot(array $filters): self
    {
        if (!empty($filters)) {
            // Per field: the field matches when all its conditions match (AND, like in where());
            // a record is excluded when any field matches. Operators are checked now, like where().
            $fields = [];
            foreach ($filters as $field => $value) {
                $fields[] = \noneDB\Internal\Query\Matcher::compileGroups([[$field => $value]])[0];
            }
            $this->whereNotFilters[] = $fields;
        }
        return $this;
    }

    /**
     * Filter where field does NOT match pattern
     * @param string $field
     * @param string $pattern
     * @return self
     */
    public function notLike(string $field, string $pattern): self
    {
        $this->notLikeFilters[] = ['field' => $field, 'pattern' => $pattern, 'like' => \noneDB\Internal\Query\Matcher::likeSpec($pattern)];
        return $this;
    }

    /**
     * Filter where field value is NOT between min and max
     * @param string $field
     * @param mixed $min
     * @param mixed $max
     * @return self
     */
    public function notBetween(string $field, $min, $max): self
    {
        $this->notBetweenFilters[] = ['field' => $field, 'min' => $min, 'max' => $max];
        return $this;
    }

    /**
     * Select only specific fields in results ("key" is always included)
     * @param array $fields
     * @return self
     */
    public function select(array $fields): self
    {
        $this->selectFields = array_values($fields);
        return $this;
    }

    /**
     * Exclude specific fields from results
     * @param array $fields
     * @return self
     */
    public function except(array $fields): self
    {
        $this->exceptFields = array_values($fields);
        return $this;
    }

    /**
     * Group results by field. get() then returns groups: ['_group' => value, '_items' => [...], '_count' => n]
     * @param string $field
     * @return self
     */
    public function groupBy(string $field): self
    {
        $this->groupByField = $field;
        return $this;
    }

    /**
     * Filter groups by aggregate condition. Only used together with groupBy(); without it, and for
     * unknown aggregates or operators, the condition is ignored (passes)
     * @param string $aggregate 'count', 'sum:field', 'avg:field', 'min:field', 'max:field'
     * @param string $operator '>', '<', '>=', '<=', '=', '!='
     * @param mixed $value
     * @return self
     */
    public function having(string $aggregate, string $operator, $value): self
    {
        $this->havingFilters[] = ['aggregate' => $aggregate, 'operator' => $operator, 'value' => $value];
        return $this;
    }

    /**
     * Case-insensitive full-text search across fields
     * @param string $term Search term
     * @param array $fields Fields to search in (empty = all fields except "key")
     * @return self
     */
    public function search(string $term, array $fields = []): self
    {
        $this->searchFilters[] = ['term' => $term, 'fields' => array_values($fields)];
        return $this;
    }

    /**
     * Join with another database
     * @param string $foreignDb Foreign database name
     * @param string $localKey Local key field
     * @param string $foreignKey Foreign key field
     * @param string|null $alias Field that receives the joined record (default: the foreign database name;
     *                           it replaces a field of the same name in the result, never in storage)
     * @return self
     */
    public function join(string $foreignDb, string $localKey, string $foreignKey, ?string $alias = null): self
    {
        $this->joinConfigs[] = [
            'foreignDb' => $foreignDb,
            'localKey' => $localKey,
            'foreignKey' => $foreignKey,
            'alias' => $alias ?? $foreignDb
        ];
        return $this;
    }

    // ==========================================
    // SPATIAL QUERY METHODS
    // ==========================================

    /**
     * Filter records within a distance from a point
     * @param string $field GeoJSON field name
     * @param float $lon Center longitude
     * @param float $lat Center latitude
     * @param float $distanceMeters Distance in meters
     * @return self
     */
    public function withinDistance(string $field, float $lon, float $lat, float $distanceMeters): self
    {
        $this->spatialFilters[] = ['type' => 'withinDistance', 'field' => $field, 'lon' => $lon, 'lat' => $lat, 'distance' => $distanceMeters];
        return $this;
    }

    /**
     * Filter records within a bounding box
     * @param string $field GeoJSON field name
     * @param float $minLon Minimum longitude
     * @param float $minLat Minimum latitude
     * @param float $maxLon Maximum longitude
     * @param float $maxLat Maximum latitude
     * @return self
     */
    public function withinBBox(string $field, float $minLon, float $minLat, float $maxLon, float $maxLat): self
    {
        $this->spatialFilters[] = ['type' => 'withinBBox', 'field' => $field, 'minLon' => $minLon, 'minLat' => $minLat, 'maxLon' => $maxLon, 'maxLat' => $maxLat];
        return $this;
    }

    /**
     * The K records nearest to a point among those matching the other filters (adds _distance in meters)
     * @param string $field GeoJSON field name
     * @param float $lon Center longitude
     * @param float $lat Center latitude
     * @param int $k Number of nearest records
     * @return self
     */
    public function nearest(string $field, float $lon, float $lat, int $k): self
    {
        $this->spatialFilters[] = ['type' => 'nearest', 'field' => $field, 'lon' => $lon, 'lat' => $lat, 'k' => max(0, $k)];
        return $this;
    }

    /**
     * Filter records within a polygon
     * @param string $field GeoJSON field name
     * @param array $polygon GeoJSON Polygon geometry
     * @return self
     */
    public function withinPolygon(string $field, array $polygon): self
    {
        $this->spatialFilters[] = ['type' => 'withinPolygon', 'field' => $field, 'polygon' => $polygon];
        return $this;
    }

    /**
     * Add _distance to every result: meters from the point to the geometry, measured like
     * withinDistance()/nearest() (0 inside a polygon, otherwise to the nearest point of the geometry).
     * It is computed before sorting, so sort('_distance') works.
     * @param string $field GeoJSON field name
     * @param float $lon Center longitude
     * @param float $lat Center latitude
     * @return self
     */
    public function withDistance(string $field, float $lon, float $lat): self
    {
        $this->distanceConfig = ['field' => $field, 'lon' => $lon, 'lat' => $lat];
        return $this;
    }

    // ==========================================
    // EXECUTION
    // ==========================================

    /**
     * Records the spatial filters allow ([key => record]); nearest() returns its candidates
     * in distance order with _distance set. Null when there are no spatial filters.
     * @param float|null $nearestRadius Only the records within this many meters for a nearest() filter
     *        (null: all records in distance order)
     * @param float|null $nearestBoundary Set when the radius was used: records with a smaller _distance
     *        are exactly those of the full list (anything outside the radius is at least this far)
     */
    private function spatialCandidates(?float $nearestRadius = null, ?float &$nearestBoundary = null): ?array
    {
        $nearestBoundary = null;
        if (empty($this->spatialFilters)) {
            return null;
        }
        $result = null;
        foreach ($this->spatialFilters as $filter) {
            switch ($filter['type']) {
                case 'withinDistance':
                    $rows = $this->db->withinDistance($this->dbname, $filter['field'], $filter['lon'], $filter['lat'], $filter['distance'], ['includeDistance' => true]);
                    break;
                case 'withinBBox':
                    $rows = $this->db->withinBBox($this->dbname, $filter['field'], $filter['minLon'], $filter['minLat'], $filter['maxLon'], $filter['maxLat']);
                    break;
                case 'nearest':
                    // Records in distance order; the k cut happens after the other filters
                    if ($filter['k'] <= 0) {
                        $rows = [];
                    } elseif ($nearestRadius !== null) {
                        $rows = $this->db->withinDistance($this->dbname, $filter['field'], $filter['lon'], $filter['lat'], $nearestRadius, ['includeDistance' => true]);
                        $nearestBoundary = round($nearestRadius, 2);
                    } else {
                        $all = max(1, $this->db->count($this->dbname));
                        $rows = $this->db->nearest($this->dbname, $filter['field'], $filter['lon'], $filter['lat'], $all, ['includeDistance' => true]);
                    }
                    break;
                case 'withinPolygon':
                    $rows = $this->db->withinPolygon($this->dbname, $filter['field'], $filter['polygon']);
                    break;
                default:
                    $rows = [];
            }
            $keyed = [];
            foreach ($rows as $row) {
                if (isset($row['key'])) {
                    $keyed[$row['key']] = $row;
                }
            }
            if ($result === null) {
                $result = $keyed;
            } elseif ($filter['type'] === 'nearest') {
                // nearest() orders and cuts by its own distance: its order and _distance win
                $result = array_intersect_key($keyed, $result);
            } else {
                // Intersect by key, keep the order and fields of the earlier result
                $result = array_intersect_key($result, $keyed);
                foreach ($result as $key => $row) {
                    if (isset($keyed[$key]['_distance']) && !isset($row['_distance'])) {
                        $result[$key]['_distance'] = $keyed[$key]['_distance'];
                    }
                }
            }
        }
        return $result;
    }

    /**
     * The plan of the query's filters (see noneDB's Planner): what field indexes, global field indexes and
     * key lookups can narrow down. Every record read is still checked against every filter.
     * @return array
     */
    private function buildPlan(): array
    {
        $where = [];
        foreach ($this->whereFilters as $group) {
            $where[] = \noneDB\Internal\Query\Planner::groupPlan($group);
        }
        $node = count($where) === 1 ? $where[0] : (empty($where) ? null : ['and', $where]);
        if (!empty($this->orWhereFilters)) {
            // where groups (all) OR any orWhere group; an empty orWhere() group matches everything
            $branches = $node === null ? [] : [$node];
            foreach ($this->orWhereFilters as $group) {
                $branches[] = \noneDB\Internal\Query\Planner::groupPlan($group);
            }
            $node = ['or', $branches];
        }
        $and = $node === null ? [] : [$node];
        foreach ($this->whereInFilters as $filter) {
            $and[] = \noneDB\Internal\Query\Planner::inPlan($filter['field'], $filter['raw'] ?? []);
        }
        foreach ($this->betweenFilters as $between) {
            $and[] = ['range', $between['field'], '$gte', $between['min']];
            $and[] = ['range', $between['field'], '$lte', $between['max']];
        }
        return \noneDB\Internal\Query\Planner::simplifyPlan(['and', $and]);
    }

    /**
     * True when the filters are one plain where() group with a key filter: find() keeps the order of
     * the keys asked for, which a scan in key order wouldn't
     */
    private function keyOrderLookup(): bool
    {
        if (count($this->whereFilters) !== 1 || !empty($this->orWhereFilters) || !array_key_exists('key', $this->whereFilters[0])) {
            return false;
        }
        foreach ($this->whereFilters[0] as $value) {
            if (\noneDB\Internal\Query\Matcher::isOperatorSpec($value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Filtered records (no join, grouping or projection)
     * @param bool $earlyExit Stop once offset+limit records are collected (only when order can't change)
     */
    private function filteredRecords(bool $earlyExit, ?int $target = null, ?int $topK = null): array
    {
        // One shared lock for every read the query makes (count, spatial rounds, records), so they
        // all see the same state of the database
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $this->kernel()->locks->withReadLock($dbname, function () use ($earlyExit, $target, $topK) {
            return $this->filteredRecordsLocked($earlyExit, $target, $topK);
        });
    }

    /**
     * @param int|null $target Matches enough to stop early (exists()); default: offset + limit without sort
     */
    private function filteredRecordsLocked(bool $earlyExit, ?int $target = null, ?int $topK = null): array
    {
        $nearest = null;
        $nearestFilters = 0;
        foreach ($this->spatialFilters as $filter) {
            if ($filter['type'] === 'nearest') {
                $nearest = $nearest === null ? $filter['k'] : min($nearest, $filter['k']);
                $nearestFilters++;
            }
        }
        // A single nearest() as the first spatial filter (its distances are the ones kept) on an indexed
        // field doesn't need every record in distance order: search a growing radius until k records match
        $nearestRadius = null;
        $total = 0;
        if ($nearestFilters === 1 && $this->spatialFilters[0]['type'] === 'nearest' && $nearest > 0
            && $this->kernel()->spatialQueries->usesSpatialIndex($this->dbname, $this->spatialFilters[0]['field'])) {
            $nearestRadius = 1000.0;
            $total = $this->db->count($this->dbname);
        }

        [$single, $where, $orWhere, $needWhere, $needAdvanced] = $this->compiledFilters();
        if ($target !== null && $earlyExit && $nearest === null) {
            // exists(): independent of sort
        } else {
            $target = ($earlyExit && $nearest === null && empty($this->sortKeys) && $this->limitCount !== null)
                ? $this->offsetCount + $this->limitCount
                : PHP_INT_MAX;
        }

        while (true) {
            $boundary = null;
            $spatial = $this->spatialCandidates($nearestRadius, $boundary);
            if ($spatial !== null) {
                $records = array_values($spatial);
                $whereApplied = false;
            } elseif ($this->keyOrderLookup()) {
                $records = $this->db->find($this->dbname, $this->whereFilters[0]);
                $records = $records === false ? [] : $records;
                $whereApplied = true;
            } else {
                // Indexes narrow the segments and keys down; the records are read in batches and the scan
                // stops once enough match. A sort with a small limit keeps only the best ones (top-k).
                return $this->scanFiltered($target, $topK);
            }

            $filtered = [];
            foreach ($records as $record) {
                if (!$whereApplied) {
                    if ($single !== null) {
                        if (!\noneDB\Internal\Query\Matcher::matchesGroup($record, $single)) {
                            continue;
                        }
                    } elseif ($needWhere && !\noneDB\Internal\Query\Matcher::matchesWhereLogic($record, $where, $orWhere)) {
                        continue;
                    }
                }
                if ($needAdvanced && !$this->matchesAdvancedFilters($record)) {
                    continue;
                }
                $filtered[] = $record;
                if (count($filtered) >= $target) {
                    break;
                }
            }

            if ($boundary !== null) {
                // Candidates closer than the radius are exactly the full list's (at the radius itself
                // rounding may leave some out). Enough matches among them: done.
                $certain = [];
                foreach ($filtered as $record) {
                    if (($record['_distance'] ?? INF) < $boundary) {
                        $certain[] = $record;
                    }
                }
                if (count($certain) >= $nearest) {
                    $filtered = $certain;
                    break;
                }
                if (count($records) >= $total) {
                    break; // every record lies within the radius: the list is complete
                }
                // Matches grow with the area (r²): aim for k from the matches so far, at least doubling
                $factor = count($certain) > 0 ? min(16.0, max(2.0, sqrt($nearest / count($certain)) * 1.25)) : 4.0;
                // Half the earth's circumference covers everything: then take the complete list
                $nearestRadius = $nearestRadius * $factor >= 20040000.0 ? null : $nearestRadius * $factor;
                continue;
            }
            break;
        }

        if ($nearest !== null) {
            // Stable on every PHP version: equal distances keep the candidate order
            $positions = array_keys($filtered);
            $distances = array_map(function ($r) {
                return $r['_distance'] ?? INF;
            }, $filtered);
            array_multisort($distances, SORT_ASC, SORT_NUMERIC, $positions, SORT_ASC, SORT_NUMERIC);
            $sorted = [];
            foreach (array_slice($positions, 0, $nearest) as $position) {
                $sorted[] = $filtered[$position];
            }
            $filtered = $sorted;
        }
        return $filtered;
    }

    /**
     * The filters compiled once per query: [the one where() group when it is the only one (no AND/OR logic
     * per record) or null, where() groups, orWhere() groups, any where/orWhere, any other filter]
     */
    private function compiledFilters(): array
    {
        $needWhere = !empty($this->whereFilters) || !empty($this->orWhereFilters);
        $where = $needWhere ? \noneDB\Internal\Query\Matcher::compileGroups($this->whereFilters) : [];
        $orWhere = $needWhere ? \noneDB\Internal\Query\Matcher::compileGroups($this->orWhereFilters) : [];
        $single = ($needWhere && count($where) === 1 && empty($orWhere)) ? $where[0] : null;
        return [$single, $where, $orWhere, $needWhere, $this->hasAdvancedFilters()];
    }

    /**
     * Visit the records matching the filters in key order through the plan's scan, none kept: $visit($key,
     * $record) returns false to stop; the first $offset matches are skipped and at most $limit visited. One
     * segment's records are held at a time. Not for spatial filters and key lookups (filteredRecordsLocked()).
     * Caller holds the lock.
     * @param bool $whole The visitor never stops: each segment is read in one go
     * @param array|null $window [from, to]: only the keys from..to (a cursor's window)
     * @return array The scan's statistics (explain())
     */
    private function eachMatch(callable $visit, bool $whole, int $offset = 0, ?int $limit = null, ?array $window = null): array
    {
        [$single, $where, $orWhere, $needWhere, $needAdvanced] = $this->compiledFilters();
        $left = $limit ?? PHP_INT_MAX;
        if ($left <= 0) {
            return [];
        }
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        $plan = $window === null ? $this->buildPlan()
            : \noneDB\Internal\Query\Planner::simplifyPlan(['and', [$this->buildPlan(), ['keyrange', $window[0], $window[1]]]]);
        return $this->kernel()->planner->scanRecords(
            $dbname,
            $plan,
            function (array $records) use ($visit, $single, $where, $orWhere, $needWhere, $needAdvanced, &$offset, &$left) {
                foreach ($records as $key => $record) {
                    if ($single !== null) {
                        if (!\noneDB\Internal\Query\Matcher::matchesGroup($record, $single)) {
                            continue;
                        }
                    } elseif ($needWhere && !\noneDB\Internal\Query\Matcher::matchesWhereLogic($record, $where, $orWhere)) {
                        continue;
                    }
                    if ($needAdvanced && !$this->matchesAdvancedFilters($record)) {
                        continue;
                    }
                    if ($offset > 0) {
                        $offset--;
                        continue;
                    }
                    if ($visit($key, $record) === false || --$left === 0) {
                        return false;
                    }
                }
                return true;
            },
            $whole
        );
    }

    /**
     * filteredRecordsLocked() without spatial filters: the plan's candidates, every filter checked
     * @param int $target Stop after this many matches
     * @param int|null $topK Keep only the best $topK by the sort keys (records arrive in key order)
     */
    private function scanFiltered(int $target, ?int $topK): array
    {
        $filtered = [];
        $prune = $topK === null ? PHP_INT_MAX : max(4 * $topK, 1024);
        $this->lastScan = $this->eachMatch(function ($key, array $record) use (&$filtered, $target, $topK, $prune) {
            $filtered[] = $record;
            if ($topK !== null) {
                if (count($filtered) > $prune) {
                    $filtered = array_slice($this->applySort($filtered), 0, $topK);
                }
            } elseif (count($filtered) >= $target) {
                return false;
            }
            return true;
        }, $target === PHP_INT_MAX);
        return $filtered;
    }

    /**
     * True when the results are the matches in key order (no groupBy(), join, sort, spatial filter,
     * withDistance() or key lookup): aggregates and last() then read them through eachMatch(), one segment
     * held at a time, instead of collecting them
     */
    private function streamsResults(): bool
    {
        return $this->groupByField === null && empty($this->joinConfigs) && empty($this->sortKeys) && empty($this->spatialFilters)
            && $this->distanceConfig === null && !$this->keyOrderLookup();
    }

    /**
     * Every record of the results in order, without projection (the aggregates): $visit($record)
     */
    private function eachResult(callable $visit): void
    {
        if (!$this->streamsResults()) {
            foreach ($this->results(false) as $record) {
                $visit($record);
            }
            return;
        }
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        $this->kernel()->locks->withReadLock($dbname, function () use ($visit) {
            $this->eachMatch(function ($key, array $record) use ($visit) {
                $visit($record);
            }, $this->limitCount === null, $this->offsetCount, $this->limitCount);
        });
    }

    /**
     * Add _distance for withDistance()
     */
    private function applyDistanceCalculation(array $records): array
    {
        if ($this->distanceConfig === null) {
            return $records;
        }
        $field = $this->distanceConfig['field'];
        foreach ($records as &$record) {
            $geometry = $record[$field] ?? null;
            if (!is_array($geometry) || !$this->db->validateGeoJSON($geometry)['valid']) {
                continue;
            }
            $distance = $this->kernel()->spatialQueries->distanceToGeometry((float)$this->distanceConfig['lon'], (float)$this->distanceConfig['lat'], $geometry);
            if (is_finite($distance)) { // a geometry without any position has no distance
                $record['_distance'] = round($distance, 4);
            }
        }
        unset($record);
        return $records;
    }

    private function applyJoins(array $records): array
    {
        foreach ($this->joinConfigs as $join) {
            if ($join['foreignKey'] === 'key') {
                // Joining on record keys: read only the keys asked for
                $keys = [];
                foreach ($records as $record) {
                    $lk = self::joinKey(\noneDB\Internal\Query\Values::fieldValue($record, $join['localKey']));
                    if (is_int($lk) && $lk >= 0) {
                        $keys[$lk] = $lk;
                    }
                }
                $foreignData = empty($keys) ? [] : $this->db->find($join['foreignDb'], ['key' => array_values($keys)]);
            } else {
                // Only the foreign records whose value can join: the local raw values (a whole number also as
                // its float and canonical string, which join it too), through the foreign field index when
                // there is one. The join identity (joinKey) is only compared, never used as a filter value.
                $values = [];
                foreach ($records as $record) {
                    $value = \noneDB\Internal\Query\Values::fieldValue($record, $join['localKey']);
                    $lk = self::joinKey($value);
                    if ($lk === null) {
                        continue;
                    }
                    if (is_int($lk)) {
                        $values['i' . $lk] = $lk;
                        $values['d' . $lk] = (float)$lk;
                        $values['s' . $lk] = (string)$lk;
                    } else {
                        $values[$lk] = $value;
                    }
                }
                $foreignData = empty($values) ? [] : $this->db->query($join['foreignDb'])->whereIn($join['foreignKey'], array_values($values))->get();
            }
            if ($foreignData === false) {
                $foreignData = [];
            }
            $foreignIndexed = [];
            foreach ($foreignData as $fRecord) {
                $fk = self::joinKey(\noneDB\Internal\Query\Values::fieldValue($fRecord, $join['foreignKey']));
                if ($fk !== null) {
                    $foreignIndexed[$fk] = $fRecord; // the last record with a key wins
                }
            }
            foreach ($records as &$record) {
                $lk = self::joinKey(\noneDB\Internal\Query\Values::fieldValue($record, $join['localKey']));
                $record[$join['alias']] = $lk !== null ? ($foreignIndexed[$lk] ?? null) : null;
            }
            unset($record);
        }
        return $records;
    }

    /**
     * Join identity of a value (only to compare, never to query): whole numbers in the int64 range,
     * 5.0 and the canonical string "5" are the same as 5 (record keys join with user_id values);
     * other floats by their bits (a float used as an array key was truncated: 1.5 joined 1); other
     * strings as themselves ("007" is not 7, "1.5" is not 1.5); booleans only booleans (true joined 1
     * and "1"); null and arrays never join.
     * @return int|string|null
     */
    private static function joinKey($v)
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            if (is_finite($v) && floor($v) === $v && $v >= -9.2233720368547758E18 && $v < 9.2233720368547758E18) {
                return (int)$v;
            }
            return 'd' . bin2hex(pack('E', $v));
        }
        if (is_string($v)) {
            if (preg_match('/\A(0|-?[1-9][0-9]*)\z/', $v) === 1 && (string)(int)$v === $v) {
                return (int)$v;
            }
            return 's' . $v;
        }
        if (is_bool($v)) {
            return $v ? 'b1' : 'b0';
        }
        return null;
    }

    private function applyGroupBy(array $records): array
    {
        $groups = [];
        // Exact identity (as distinct()): json_encode() followed serialize_precision and split -0.0 from 0.0
        $valueKey = $this->kernel()->values->valueKeyFunction();
        foreach ($records as $record) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $this->groupByField);
            $groupKey = $valueKey($value);
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = ['_group' => $value, '_items' => [], '_count' => 0];
            }
            $groups[$groupKey]['_items'][] = $record;
            $groups[$groupKey]['_count']++;
        }

        foreach ($this->havingFilters as $having) {
            if (!in_array($having['operator'], ['>', '<', '>=', '<=', '=', '!='], true)) {
                continue; // unknown operator: the condition is ignored (for every group)
            }
            $groups = array_filter($groups, function ($group) use ($having) {
                $of = self::aggregateOf($having['aggregate']);
                if ($of === null) {
                    return true; // unknown aggregate: ignored
                }
                $state = self::aggregateStart($of);
                foreach ($group['_items'] as $item) {
                    $state = self::aggregateAdd($state, $of, $item);
                }
                return self::havingHolds(self::aggregateValue($state, $of), $having);
            });
        }
        return array_values($groups);
    }

    private function applySort(array $records): array
    {
        if (empty($this->sortKeys) || count($records) < 2) {
            return $records;
        }
        // Every sort field becomes two columns, kind and value (noneDB::sortKey), sorted by
        // array_multisort with the same comparison as <=>. The original position is the last column,
        // so records that compare equal keep their order (a stable sort on every PHP version).
        $records = array_values($records);
        $sortKey = $this->kernel()->values->sortKeyFunction();
        $columns = [];
        foreach ($this->sortKeys as $sk) {
            $kinds = [];
            $values = [];
            $field = $sk['field'];
            foreach ($records as $record) {
                [$kinds[], $values[]] = $sortKey(is_array($record) ? ($record[$field] ?? \noneDB\Internal\Query\Values::fieldValue($record, $field)) : null);
            }
            $order = $sk['order'] === 'desc' ? SORT_DESC : SORT_ASC;
            array_push($columns, $kinds, $order, SORT_REGULAR, $values, $order, SORT_REGULAR);
        }
        $columns[] = array_keys($records);
        array_multisort(...$columns);
        $sorted = [];
        foreach ($columns[count($columns) - 1] as $position) {
            $sorted[] = $records[$position];
        }
        return $sorted;
    }

    private function applyProjection(array $records): array
    {
        if (empty($this->selectFields) && empty($this->exceptFields)) {
            return $records;
        }
        if ($this->groupByField !== null) {
            // Group rows: _group, _count and _items in select()/except() apply to the group rows; other
            // fields apply to the items of each group (select(['name']) must not empty a group)
            $groupFields = ['_group', '_count', '_items'];
            $select = $this->selectFields;
            $except = $this->exceptFields;
            $this->selectFields = array_values(array_diff($select, $groupFields));
            $this->exceptFields = array_values(array_diff($except, $groupFields));
            $groupBy = $this->groupByField;
            $this->groupByField = null;
            try {
                foreach ($records as &$group) {
                    if (!empty($this->selectFields) || !empty($this->exceptFields)) {
                        $group['_items'] = $this->applyProjection($group['_items']);
                    }
                    $keep = array_values(array_intersect($select, $groupFields));
                    if (!empty($keep)) {
                        if (!empty($this->selectFields)) {
                            $keep[] = '_items';
                        }
                        $group = array_intersect_key($group, array_flip($keep));
                    }
                    foreach (array_intersect($except, $groupFields) as $field) {
                        unset($group[$field]);
                    }
                }
                unset($group);
            } finally {
                $this->groupByField = $groupBy;
                $this->selectFields = $select;
                $this->exceptFields = $except;
            }
            return $records;
        }
        return array_map(function ($record) {
            if (!empty($this->selectFields)) {
                $filtered = [];
                foreach ($this->selectFields as $field) {
                    if (array_key_exists($field, $record)) {
                        $filtered[$field] = $record[$field]; // the top-level key of that name, as it is
                    } else {
                        $value = \noneDB\Internal\Query\Values::fieldValue($record, $field, $found);
                        if ($found) {
                            // A path keeps its nesting
                            $filtered = \noneDB\Internal\Query\UpdateOps::write($filtered, (string)$field, $value, 'the projection');
                        }
                    }
                }
                if (isset($record['key']) && !array_key_exists('key', $filtered)) {
                    $filtered['key'] = $record['key'];
                }
                if ($this->distanceConfig !== null && isset($record['_distance']) && !array_key_exists('_distance', $filtered)) {
                    $filtered['_distance'] = $record['_distance'];
                }
                return $filtered;
            }
            foreach ($this->exceptFields as $field) {
                $record = \noneDB\Internal\Query\UpdateOps::remove($record, (string)$field);
            }
            return $record;
        }, $records);
    }

    /**
     * How the query reads its records: per segment whether it is skipped (a global field index or
     * the keys rule it out), read through an index (candidates) or scanned; how it sorts (top-k, full) and
     * whether it stops early. Every record read is checked against every filter ("residual": always).
     * Nothing is built or written; an index a query would build first counts as a scan. With $analyze the
     * query runs too and "actual" reports what it read and returned.
     * @return array
     */
    public function explain(bool $analyze = false): array
    {
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        $plan = $this->buildPlan();
        $info = $this->kernel()->planner->explainPlan($dbname, $plan);
        $segments = $info['segments'];
        $lateJoins = !empty($this->joinConfigs) && $this->groupByField === null && !$this->sortsByJoinAlias();
        $topK = $this->topKSize($lateJoins);
        if (!empty($this->spatialFilters)) {
            $access = 'spatial';
        } elseif ($segments['total'] === 0 || $segments['skipped'] === $segments['total']) {
            $access = 'none';
        } elseif ($segments['scanned'] === 0) {
            $access = 'index';
        } elseif ($segments['indexed'] === 0) {
            $access = 'scan';
        } else {
            $access = 'mixed';
        }
        $joins = [];
        foreach ($this->joinConfigs as $join) {
            $joins[] = ['db' => $join['foreignDb'], 'on' => $join['localKey'] . ' = ' . $join['foreignKey'],
                'strategy' => $join['foreignKey'] === 'key' ? 'key-lookup' : 'in-lookup', 'when' => $lateJoins ? 'after-slice' : 'before-sort'];
        }
        $result = [
            'explain' => 1,
            'db' => $this->dbname,
            'sharded' => $info['sharded'],
            'access' => $access,
            'segments' => $segments,
            'plan' => $info['plan'],
            'planTruncated' => $info['planTruncated'] ?? false,
            'estimatedRead' => $info['estimatedRead'],
            'filter' => $this->keyOrderLookup() ? ['keys-in-filter-order'] : $plan,
            'residual' => true,
            'spatial' => empty($this->spatialFilters) ? null : array_column($this->spatialFilters, 'type'),
            'sort' => empty($this->sortKeys) ? 'none' : ($topK !== null ? 'top-k' : 'full'),
            'earlyExit' => empty($this->sortKeys) && $this->groupByField === null && $this->limitCount !== null
                && (empty($this->joinConfigs) || $lateJoins) && empty($this->spatialFilters),
            'joins' => $joins,
            'groupBy' => $this->groupByField,
        ];
        if ($analyze) {
            $this->lastScan = null;
            $start = microtime(true);
            $rows = $this->get();
            $result['actual'] = [
                'recordsRead' => $this->lastScan['recordsRead'] ?? null,
                'segmentsRead' => $this->lastScan === null ? null : $this->lastScan['segments'] - $this->lastScan['skipped'],
                'returned' => count($rows),
                'ms' => round((microtime(true) - $start) * 1000, 3),
            ];
        }
        return $result;
    }

    /**
     * Execute query and get all results
     * @return array
     */
    public function get(): array
    {
        return $this->results(true);
    }

    /**
     * get() with or without select()/except() (aggregates read the fields themselves)
     */
    private function results(bool $project): array
    {
        if (!empty($this->joinConfigs)) {
            // Every database of the query read in one consistent state (shared locks held together)
            $databases = array_merge([$this->dbname], array_column($this->joinConfigs, 'foreignDb'));
            return $this->kernel()->snapshot->withSnapshot($databases, function () use ($project) {
                return $this->resultsLocked($project);
            });
        }
        return $this->resultsLocked($project);
    }

    private function resultsLocked(bool $project): array
    {
        // Joins only add fields: without groupBy() and without sorting by a join alias they run on the
        // records left after sort, offset and limit, which also allows stopping early
        $lateJoins = !empty($this->joinConfigs) && $this->groupByField === null && !$this->sortsByJoinAlias();
        $canEarlyExit = (empty($this->joinConfigs) || $lateJoins) && $this->groupByField === null && empty($this->sortKeys);
        $results = $this->filteredRecords($canEarlyExit, null, $this->topKSize($lateJoins));
        $results = $this->applyDistanceCalculation($results);
        if (!$lateJoins) {
            $results = $this->applyJoins($results);
        }
        if ($this->groupByField !== null) {
            $results = $this->applyGroupBy($results); // having() only applies to groups
        }
        $results = $this->applySort($results);
        if ($this->offsetCount > 0 || $this->limitCount !== null) {
            $results = array_slice($results, $this->offsetCount, $this->limitCount);
        }
        if ($lateJoins) {
            $results = $this->applyJoins($results);
        }
        return $project ? $this->applyProjection($results) : $results;
    }

    /**
     * Size of the top-k a sorted query with a small limit needs (offset + limit), or null: no limit, a
     * large one, grouping, joins before the sort, or a sort by withDistance()'s _distance
     */
    private function topKSize(bool $lateJoins): ?int
    {
        if (empty($this->sortKeys) || $this->limitCount === null || $this->groupByField !== null
            || (!empty($this->joinConfigs) && !$lateJoins) || $this->distanceConfig !== null) {
            return null;
        }
        $k = $this->offsetCount + $this->limitCount;
        return $k <= 1000 ? max(1, $k) : null;
    }

    /** A sort key that is a join alias, or a path into the joined record ("alias.field"): the join runs first */
    private function sortsByJoinAlias(): bool
    {
        $aliases = array_column($this->joinConfigs, 'alias');
        foreach ($this->sortKeys as $sk) {
            $field = (string)$sk['field'];
            foreach ($aliases as $alias) {
                if ($field === $alias || strncmp($field, $alias . '.', strlen($alias) + 1) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The records a write (update/delete/removeFields) applies to, one segment at a time: $apply($dbname,
     * segment, [key => record]) once a segment's matches are complete. Filters, sort, offset and limit apply;
     * select/except/join don't matter. Without sort, spatial filters and a key lookup the matches stream from
     * the scan (one segment held); otherwise the target keys come first and their records are read segment by
     * segment. Caller holds the exclusive lock.
     */
    private function eachTargetSegment(callable $apply): void
    {
        if ($this->groupByField !== null) {
            throw new \LogicException('noneDB: a write of the query builder (update(), modify(), upsert(), increment(), decrement(), delete(), removeFields(), findOneAndUpdate(), findOneAndDelete()) cannot be combined with groupBy()');
        }
        $kernel = $this->kernel();
        $dbname = $kernel->layout->normalizeDbName($this->dbname);
        $kernel->buffer->flushPendingBuffers($dbname);
        // A missing database has no segments: nothing is written, and the filters are still checked
        if (!empty($this->sortKeys) || !empty($this->spatialFilters) || $this->keyOrderLookup()) {
            foreach ($kernel->findFilter->segmentMatches($dbname, ['key' => $this->targetKeys()]) as $segment => $records) {
                $apply($dbname, $segment, $records);
            }
            return;
        }
        $size = $kernel->segments->isSharded($dbname) ? $kernel->segments->shardSizeOf($dbname) : null;
        $segment = null;
        $held = [];
        $this->eachMatch(function ($key, array $record) use ($apply, $dbname, $size, &$segment, &$held) {
            $of = $size === null ? null : intdiv($key, $size);
            if (!empty($held) && ($of !== $segment || count($held) >= \noneDB\Internal\Storage\RecordIO::BATCH)) {
                $apply($dbname, $segment, $held); // the scan is past that segment, or holds a batch of it
                $held = [];
            }
            $segment = $of;
            $held[$key] = $record;
        }, $this->limitCount === null, $this->offsetCount, $this->limitCount);
        if (!empty($held)) {
            $apply($dbname, $segment, $held);
        }
    }

    /**
     * Keys of the records a write applies to when sort, spatial filters or a key lookup decide (see
     * eachTargetSegment())
     * @return int[]
     */
    private function targetKeys(): array
    {
        // A sort with a small limit keeps only the best offset + limit records while it reads (top-k)
        $records = $this->applySort($this->applyDistanceCalculation($this->filteredRecords(empty($this->sortKeys), null, $this->topKSize(true))));
        if ($this->offsetCount > 0 || $this->limitCount !== null) {
            $records = array_slice($records, $this->offsetCount, $this->limitCount);
        }
        $keys = [];
        foreach ($records as $record) {
            if (isset($record['key']) && is_int($record['key'])) {
                $keys[] = $record['key'];
            }
        }
        return $keys;
    }

    /**
     * Run a write under the database's exclusive lock, so selecting and writing are one atomic step
     * ($op: the operation, for getDurability())
     */
    private function withWriteLock(callable $fn, string $op)
    {
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $this->kernel()->locks->withLock($dbname, true, $fn, $op);
    }

    /**
     * Get first matching record
     * @return array|null
     */
    public function first(): ?array
    {
        $originalLimit = $this->limitCount;
        $this->limitCount = $originalLimit === null ? 1 : min(1, $originalLimit); // limit(0): nothing
        try {
            $results = $this->get();
        } finally {
            $this->limitCount = $originalLimit;
        }
        return $results[0] ?? null;
    }

    /**
     * Get last matching record
     * @return array|null
     */
    public function last(): ?array
    {
        if (!$this->streamsResults()) {
            $results = $this->get();
            return count($results) > 0 ? $results[count($results) - 1] : null;
        }
        $last = null;
        $this->eachResult(function (array $record) use (&$last) {
            $last = $record;
        });
        return $last === null ? null : $this->applyProjection([$last])[0];
    }

    /**
     * Count matching records (groups, with groupBy())
     * @return int
     */
    public function count(): int
    {
        if ($this->isUnfiltered()) {
            return $this->db->count($this->dbname, 0);
        }
        if ($this->groupByField !== null) {
            return count($this->get());
        }
        if (empty($this->spatialFilters) && !$this->keyOrderLookup()) {
            return $this->countMatches(); // record by record, none kept in memory
        }
        $results = $this->filteredRecords(true);
        if ($this->offsetCount > 0 || $this->limitCount !== null) {
            $results = array_slice($results, $this->offsetCount, $this->limitCount);
        }
        return count($results);
    }

    private function countMatches(): int
    {
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $this->kernel()->locks->withReadLock($dbname, function () {
            $count = 0;
            $this->eachMatch(function () use (&$count) {
                $count++;
            }, $this->limitCount === null, $this->offsetCount, $this->limitCount);
            return $count;
        });
    }

    /**
     * True when count() can use the stored counters
     * @return bool
     */
    private function isUnfiltered(): bool
    {
        return empty($this->whereFilters)
            && empty($this->orWhereFilters)
            && !$this->hasAdvancedFilters()
            && empty($this->spatialFilters)
            && $this->groupByField === null
            && empty($this->havingFilters)
            && $this->limitCount === null
            && $this->offsetCount === 0;
    }

    /**
     * Check if any records match
     * @return bool
     */
    public function exists(): bool
    {
        if ($this->limitCount === 0) {
            return false;
        }
        if ($this->groupByField !== null || !empty($this->havingFilters)) {
            return $this->first() !== null; // having() may drop every group: no early exit
        }
        // Sort, joins and projection don't change whether a record exists: stop at offset + 1 matches
        return count($this->filteredRecords(true, $this->offsetCount + 1)) > $this->offsetCount;
    }

    // ==========================================
    // AGGREGATION METHODS
    // ==========================================

    /**
     * The numbers of a field in the results (booleans and non-numeric values are left out)
     */
    private function numericTotal(string $field): \noneDB\Internal\Query\Accumulator
    {
        $total = new \noneDB\Internal\Query\Accumulator();
        $this->eachResult(function (array $record) use ($field, $total) {
            $total->add(\noneDB\Internal\Query\Values::fieldValue($record, $field));
        });
        return $total;
    }

    /**
     * Sum of field values: an int while every number is an int and the sum fits, else a float
     * @param string $field
     * @return int|float
     */
    public function sum(string $field): int|float
    {
        return $this->numericTotal($field)->sum();
    }

    /**
     * Average of field values (0.0 when there is no number)
     * @param string $field
     * @return float
     */
    public function avg(string $field): float
    {
        return $this->numericTotal($field)->avg();
    }

    /**
     * Minimum value of field (same ordering as sort())
     * @param string $field
     * @return mixed|null
     */
    public function min(string $field)
    {
        $min = null;
        $found = false;
        $this->eachResult(function (array $record) use ($field, &$min, &$found) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $field);
            if ($value !== null && (!$found || \noneDB\Internal\Query\Values::compareSortValues($value, $min) < 0)) {
                $min = $value;
                $found = true;
            }
        });
        return $min;
    }

    /**
     * Maximum value of field (same ordering as sort())
     * @param string $field
     * @return mixed|null
     */
    public function max(string $field)
    {
        $max = null;
        $found = false;
        $this->eachResult(function (array $record) use ($field, &$max, &$found) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $field);
            if ($value !== null && (!$found || \noneDB\Internal\Query\Values::compareSortValues($value, $max) > 0)) {
                $max = $value;
                $found = true;
            }
        });
        return $max;
    }

    /**
     * Several aggregates in one pass: [name => 'count' | 'sum:field' | 'avg:field' | 'min:field' | 'max:field'] (sum and
     * avg as sum()/avg(); min and max over the numbers, as having() takes them). Without groupBy(): one row over the
     * records (offset/limit select the records). With groupBy(g): one row per group, [g => its value] + the aggregates,
     * in order of first appearance; having() filters the groups; sort()/offset()/limit() apply to the rows.
     * @return array[]
     * @throws \InvalidArgumentException for an invalid spec
     */
    public function aggregate(array $spec): array
    {
        if ($spec === []) {
            throw new \InvalidArgumentException('noneDB: aggregate() needs at least one aggregate');
        }
        $of = [];
        foreach ($spec as $name => $aggregate) {
            $parsed = is_string($name) && $name !== '' && is_string($aggregate) ? self::aggregateOf($aggregate) : null;
            if ($parsed === null) {
                throw new \InvalidArgumentException('noneDB: invalid aggregate ' . var_export($name, true) . ' => ' . var_export($aggregate, true)
                    . " (name => 'count', 'sum:field', 'avg:field', 'min:field' or 'max:field')");
            }
            $of[$name] = $parsed;
        }
        if ($this->groupByField === null) {
            $state = array_map([self::class, 'aggregateStart'], $of);
            $this->eachResult(function (array $record) use ($of, &$state) {
                foreach ($of as $name => $o) {
                    $state[$name] = self::aggregateAdd($state[$name], $o, $record);
                }
            });
            return [self::aggregateRow($state, $of)];
        }
        $group = $this->groupByField;
        if (isset($of[$group])) {
            throw new \InvalidArgumentException("noneDB: '{$group}' is the groupBy() field of the rows, not a name for an aggregate");
        }
        $having = [];
        foreach ($this->havingFilters as $i => $condition) {
            $parsed = in_array($condition['operator'], ['>', '<', '>=', '<=', '=', '!='], true) ? self::aggregateOf($condition['aggregate']) : null;
            if ($parsed !== null) {
                $having[$i] = $parsed; // unknown aggregates and operators are ignored, as get() ignores them
            }
        }
        // The records stream once (no grouping, sort or slice of records): the rows are grouped, sorted and sliced
        $saved = [$this->groupByField, $this->sortKeys, $this->offsetCount, $this->limitCount];
        [$this->groupByField, $this->sortKeys, $this->offsetCount, $this->limitCount] = [null, [], 0, null];
        $groups = [];
        try {
            $this->eachResult(function (array $record) use ($group, $of, $having, &$groups) {
                $value = \noneDB\Internal\Query\Values::fieldValue($record, $group);
                $id = \noneDB\Internal\Query\Values::valueKey($value);
                if (!isset($groups[$id])) {
                    $groups[$id] = [$value, array_map([self::class, 'aggregateStart'], $of), array_map([self::class, 'aggregateStart'], $having)];
                }
                foreach ($of as $name => $o) {
                    $groups[$id][1][$name] = self::aggregateAdd($groups[$id][1][$name], $o, $record);
                }
                foreach ($having as $i => $o) {
                    $groups[$id][2][$i] = self::aggregateAdd($groups[$id][2][$i], $o, $record);
                }
            });
        } finally {
            [$this->groupByField, $this->sortKeys, $this->offsetCount, $this->limitCount] = $saved;
        }
        $rows = [];
        foreach ($groups as [$value, $state, $held]) {
            foreach ($having as $i => $o) {
                if (!self::havingHolds(self::aggregateValue($held[$i], $o), $this->havingFilters[$i])) {
                    continue 2;
                }
            }
            $rows[] = [$group => $value] + self::aggregateRow($state, $of);
        }
        $rows = $this->applySort($rows);
        return $this->offsetCount > 0 || $this->limitCount !== null ? array_slice($rows, $this->offsetCount, $this->limitCount) : $rows;
    }

    /**
     * An aggregate of having() and aggregate(): ['count', null] or [sum|avg|min|max, field]; null when it isn't one
     */
    private static function aggregateOf(string $aggregate): ?array
    {
        if ($aggregate === 'count') {
            return ['count', null];
        }
        return preg_match('/\A(sum|avg|min|max):(.+)\z/s', $aggregate, $m) === 1 ? [$m[1], $m[2]] : null;
    }

    /**
     * The state of an aggregate before any record: a count, an Accumulator (sum, avg), the best number so far (min, max)
     */
    private static function aggregateStart(array $of)
    {
        if ($of[0] === 'count') {
            return 0;
        }
        return $of[0] === 'sum' || $of[0] === 'avg' ? new \noneDB\Internal\Query\Accumulator() : null;
    }

    /**
     * The state after one more record
     */
    private static function aggregateAdd($state, array $of, array $record)
    {
        if ($of[0] === 'count') {
            return $state + 1;
        }
        $value = \noneDB\Internal\Query\Values::fieldValue($record, $of[1]);
        if ($state instanceof \noneDB\Internal\Query\Accumulator) {
            $state->add($value);
            return $state;
        }
        $number = \noneDB\Internal\Query\Accumulator::number($value);
        return $number !== null && ($state === null || ($of[0] === 'min' ? $number < $state : $number > $state)) ? $number : $state;
    }

    /**
     * The value of an aggregate: the count, sum(), avg(), or the smallest/largest number (null when there is none)
     * @return int|float|null
     */
    private static function aggregateValue($state, array $of)
    {
        if ($of[0] === 'sum') {
            return $state->sum();
        }
        return $of[0] === 'avg' ? $state->avg() : $state;
    }

    private static function aggregateRow(array $state, array $of): array
    {
        $row = [];
        foreach ($of as $name => $o) {
            $row[$name] = self::aggregateValue($state[$name], $o);
        }
        return $row;
    }

    /**
     * Whether a group's aggregate passes a having() condition (an aggregate of none never does)
     */
    private static function havingHolds($value, array $having): bool
    {
        if ($value === null) {
            return false;
        }
        switch ($having['operator']) {
            case '>': return $value > $having['value'];
            case '<': return $value < $having['value'];
            case '>=': return $value >= $having['value'];
            case '<=': return $value <= $having['value'];
            case '=': return $value == $having['value'];
            default: return $value != $having['value']; // '!=' (the others are never passed in)
        }
    }

    /**
     * Get unique values of field
     * @param string $field
     * @return array
     */
    public function distinct(string $field): array
    {
        $seen = [];
        $values = [];
        $this->eachResult(function (array $record) use ($field, &$seen, &$values) {
            \noneDB\Internal\Query\Values::collectUnique([$record], $field, $seen, $values);
        });
        return $values;
    }

    // ==========================================
    // CURSORS
    // ==========================================

    /**
     * The records of the query a batch at a time, key => record (projected as get() projects), without a lock held
     * while the caller runs: each batch is read under a shared lock of its own, so the caller may write meanwhile and
     * other processes too. Without sort() and a key list: ascending keys, up to the highest key when the cursor
     * started (records inserted later are not returned); each key at most once; a record changed between batches as
     * it is when its batch is read, one deleted before its batch not at all. With sort() or a key list: the keys come
     * first (one shared lock, in that order), then the records a batch at a time, each checked against the filters
     * again. Not a snapshot.
     * @return \Generator
     * @throws \InvalidArgumentException for a batch below 1
     * @throws \LogicException with groupBy(), join() or a spatial filter (get() reads those)
     */
    public function cursor(int $batch = 1000): \Generator
    {
        if ($batch < 1) {
            throw new \InvalidArgumentException('noneDB: cursor() needs a batch of at least 1');
        }
        if ($this->groupByField !== null || !empty($this->joinConfigs) || !empty($this->spatialFilters)) {
            throw new \LogicException('noneDB: cursor() and chunk() read the records of one database: with groupBy(), join() or a spatial filter use get()');
        }
        $kernel = $this->kernel();
        $dbname = $kernel->layout->normalizeDbName($this->dbname);
        if (!empty($this->sortKeys) || $this->keyOrderLookup()) {
            yield from $this->cursorOfKeys($dbname, $batch);
            return;
        }
        $top = $kernel->locks->withReadLock($dbname, function () use ($kernel, $dbname) {
            $info = $kernel->segments->dbExists($dbname) ? $kernel->shardInfo->getShardInfoUnlocked($dbname) : false;
            return $info === false ? -1 : $info['nextKey'] - 1;
        });
        // Windows of keys: each one costs its width, so the whole cursor costs the keys once
        $width = max(4096, $batch);
        $offset = $this->offsetCount;
        $left = $this->limitCount ?? PHP_INT_MAX;
        $from = 0;
        while ($left > 0 && $from <= $top) {
            $to = $top - $from < $width ? $top : $from + $width - 1;
            $want = min($batch, $left);
            $rows = [];
            $last = null;
            $kernel->locks->withReadLock($dbname, function () use ($from, $to, $want, &$rows, &$last, &$offset) {
                $this->eachMatch(function ($key, array $record) use ($want, &$rows, &$last, &$offset) {
                    $last = $key;
                    if ($offset > 0) {
                        $offset--;
                        return true;
                    }
                    $rows[$key] = $record;
                    return count($rows) < $want;
                }, false, 0, null, [$from, $to]);
            });
            // A full batch: the next one starts after its last key; else the window is done
            $from = count($rows) === $want ? $last + 1 : $to + 1;
            foreach ($rows as $key => $record) {
                yield $key => $this->projectOne($record);
            }
            $left -= count($rows);
        }
    }

    /**
     * cursor() with sort() or a key list: the target keys under one shared lock, then their records a batch at a time.
     * A sort of every match (no small limit, no key list) takes only each match's sort columns and key, in runs that
     * go to temporary files past their budget (SortRuns): the memory is a run and a batch, not every match.
     */
    private function cursorOfKeys(string $dbname, int $batch): \Generator
    {
        $kernel = $this->kernel();
        $sorted = !empty($this->sortKeys) && !$this->keyOrderLookup() && $this->topKSize(true) === null;
        $keys = $kernel->locks->withReadLock($dbname, function () use ($kernel, $dbname, $sorted) {
            if (!$kernel->segments->dbExists($dbname)) {
                return [];
            }
            return $sorted ? $this->sortedKeys() : $this->targetKeys();
        });
        [$single, $where, $orWhere, $needWhere, $needAdvanced] = $this->compiledFilters();
        foreach (self::chunksOf($keys, $batch) as $chunk) {
            $records = $kernel->locks->withReadLock($dbname, function () use ($kernel, $dbname, $chunk) {
                return $kernel->segments->dbExists($dbname) ? $kernel->findFilter->selectRecords($dbname, ['key' => $chunk]) : [];
            });
            foreach ($records as $key => $record) {
                // Changed since the keys were taken: still a match?
                if ($single !== null ? !\noneDB\Internal\Query\Matcher::matchesGroup($record, $single)
                    : $needWhere && !\noneDB\Internal\Query\Matcher::matchesWhereLogic($record, $where, $orWhere)) {
                    continue;
                }
                if ($needAdvanced && !$this->matchesAdvancedFilters($record)) {
                    continue;
                }
                yield $key => $this->projectOne($record);
            }
        }
    }

    /**
     * The order of every match: the matches stream through SortRuns, which holds their sort columns (applySort()'s)
     * and keys, now, under the shared lock the caller holds (a generator would scan once its first key is asked for,
     * after the lock is gone). The keys come after it is released, through the runs, after offset() and limit().
     */
    private function sortedKeys(): \Generator
    {
        $runs = new \noneDB\Internal\Storage\SortRuns(array_column($this->sortKeys, 'order'));
        $fields = array_column($this->sortKeys, 'field');
        $this->eachMatch(function ($key, array $record) use ($runs, $fields) {
            if ($this->distanceConfig !== null) {
                $record = $this->applyDistanceCalculation([$record])[0];
            }
            $columns = [];
            foreach ($fields as $field) {
                [$columns[], $columns[]] = \noneDB\Internal\Query\Values::sortKey($record[$field] ?? \noneDB\Internal\Query\Values::fieldValue($record, $field));
            }
            $runs->add($columns, $key);
        }, true);
        return self::keysOfRuns($runs, $this->offsetCount, $this->limitCount);
    }

    /**
     * The keys of a sort's runs in order, the first $offset left out, at most $limit: no database file is read
     * @return \Generator
     */
    private static function keysOfRuns(\noneDB\Internal\Storage\SortRuns $runs, int $offset, ?int $limit): \Generator
    {
        $left = $limit ?? PHP_INT_MAX;
        foreach ($runs->keys() as $key) {
            if ($left <= 0) {
                return;
            }
            if ($offset > 0) {
                $offset--;
                continue;
            }
            $left--;
            yield $key;
        }
    }

    /**
     * Lists of up to $size keys from a list or a generator of keys
     * @return \Generator
     */
    private static function chunksOf(iterable $keys, int $size): \Generator
    {
        $chunk = [];
        foreach ($keys as $key) {
            $chunk[] = $key;
            if (count($chunk) === $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * One record as get() returns it (withDistance()'s _distance, select()/except())
     */
    private function projectOne(array $record): array
    {
        return $this->applyProjection($this->applyDistanceCalculation([$record]))[0];
    }

    /**
     * Run $fn with the records of the query, up to $size at a time (a list, in cursor() order); $fn returning false
     * stops. No lock is held while $fn runs (cursor()).
     * @throws \InvalidArgumentException for a size below 1
     */
    public function chunk(int $size, callable $fn): void
    {
        if ($size < 1) {
            throw new \InvalidArgumentException('noneDB: chunk() needs a size of at least 1');
        }
        $records = [];
        foreach ($this->cursor($size) as $record) {
            $records[] = $record;
            if (count($records) === $size) {
                if ($fn($records) === false) {
                    return;
                }
                $records = [];
            }
        }
        if ($records !== []) {
            $fn($records);
        }
    }
    // ==========================================
    // WRITE METHODS
    // ==========================================

    /**
     * Set fields of the matching records (sort/offset/limit select which ones): modify(['set' => $set])
     * @param array $set field => value
     * @return array ["n" => matching records] or ["n" => 0, "error" => message]
     */
    public function update(array $set): array
    {
        return $this->modify(['set' => $set]);
    }

    /**
     * Change the matching records with update operators (sort/offset/limit select which ones): set, unset, rename,
     * inc, mul, min, max, push, addToSet, pull, pop (docs/QUERY.md). Selection and write are one atomic step.
     * @return array ["n" => matching records] or ["n" => 0, "error" => message] (nothing changed)
     */
    public function modify(array $ops): array
    {
        return $this->writeOps($ops, false);
    }

    /**
     * modify(), or, when nothing matches, insert one record: the equality fields of the where() groups, then
     * setOnInsert, then the operators
     * @return array ["n" => matching records] (+ "upserted" => key of the new record) or ["n" => 0, "error" => message]
     */
    public function upsert(array $ops): array
    {
        return $this->writeOps($ops, true);
    }

    /**
     * Add an amount to a field of the matching records: modify(['inc' => [$field => $by]])
     * @param int|float $by
     */
    public function increment(string $field, $by = 1): array
    {
        return $this->modify(['inc' => [$field => $by]]);
    }

    /**
     * Subtract an amount from a field of the matching records
     * @param int|float $by
     */
    public function decrement(string $field, $by = 1): array
    {
        return $this->modify(['inc' => [$field => \noneDB\Internal\Query\UpdateOps::negated($by)]]);
    }

    private function writeOps(array $ops, bool $upsert): array
    {
        $txn = $this->kernel()->rt->txn;
        if ($txn !== null && !$txn['in']) {
            // Inside a transaction: an answer with an error is thrown, and a failure ends the transaction
            return $this->kernel()->transaction->write($this->dbname, function () use ($ops, $upsert) {
                return $this->writeOps($ops, $upsert);
            });
        }
        $crud = $this->kernel()->crud;
        $error = $crud->opsError($ops, $upsert) ?? $this->upsertFilterError($upsert);
        if ($error !== null) {
            return ['n' => 0, 'error' => $error];
        }
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $crud->refusable($dbname, function () use ($ops, $upsert, $crud, $dbname) {
            $n = 0;
            $this->eachTargetSegment(function (string $dbname, ?int $segment, array $records) use ($ops, $crud, &$n) {
                $n += count($crud->applyOps($dbname, $segment, $records, $ops));
            });
            if ($n > 0 || !$upsert) {
                return ['n' => $n];
            }
            return ['n' => 0, 'upserted' => $crud->insertOne($dbname, \noneDB\Internal\Query\UpdateOps::upsertRecord($this->whereFilters, $ops))];
        }, 'update');
    }

    /**
     * An upsert can't choose a record's key: a where() group naming "key" is an error
     */
    private function upsertFilterError(bool $upsert): ?string
    {
        if ($upsert) {
            foreach ($this->whereFilters as $group) {
                if (\noneDB\Internal\Query\UpdateOps::filterNamesKey($group)) {
                    return 'upsert filter cannot contain key';
                }
            }
        }
        return null;
    }

    /**
     * Change the first matching record (filters, sort, offset) with update operators; selection and write are one
     * atomic step
     * @param array $options 'return' => 'before' (default) | 'after'; 'upsert' => bool (nothing matched: insert as
     *                       upsert() does; 'after' returns the new record)
     * @return array|null The record before or after the change; null when nothing matched
     * @throws \InvalidArgumentException for invalid operators or options
     * @throws \RuntimeException WRITE_REJECTED when an operator doesn't apply to the record (nothing changed)
     */
    public function findOneAndUpdate(array $ops, array $options = []): ?array
    {
        \noneDB\Internal\Config\Configuration::checkNames($options, ['return', 'upsert'], 'option', ' of findOneAndUpdate()');
        $return = $options['return'] ?? 'before';
        if ($return !== 'before' && $return !== 'after') {
            throw new \InvalidArgumentException("noneDB: 'return' must be 'before' or 'after'");
        }
        $upsert = isset($options['upsert']) && \noneDB\Internal\Config\Configuration::optionBool('upsert', $options['upsert']);
        $crud = $this->kernel()->crud;
        $error = $crud->opsError($ops, $upsert) ?? $this->upsertFilterError($upsert);
        if ($error !== null) {
            throw new \InvalidArgumentException("noneDB: {$error}");
        }
        return $this->writeFirst('findOneAndUpdate', function (string $dbname, ?int $segment, int $key, array $record) use ($ops, $return, $crud) {
            $after = $crud->applyOps($dbname, $segment, [$key => $record], $ops)[$key];
            return $return === 'after' ? $after : $record;
        }, !$upsert ? null : function (string $dbname) use ($ops, $return, $crud) {
            $record = \noneDB\Internal\Query\UpdateOps::upsertRecord($this->whereFilters, $ops);
            $record['key'] = $crud->insertOne($dbname, $record);
            return $return === 'after' ? $record : null;
        });
    }

    /**
     * Delete the first matching record (filters, sort, offset); selection and delete are one atomic step
     * @return array|null The deleted record; null when nothing matched
     */
    public function findOneAndDelete(): ?array
    {
        return $this->writeFirst('findOneAndDelete', function (string $dbname, ?int $segment, int $key, array $record) {
            $this->kernel()->writer->deleteSegmentRecords($dbname, $segment, [$key => $record]);
            return $record;
        });
    }

    /**
     * The first record of the query (filters, sort, offset; limit(0): none) under the exclusive lock:
     * $write($dbname, $segment, $key, $record) or, when none matches, $none($dbname) gives the result
     */
    private function writeFirst(string $op, callable $write, ?callable $none = null): ?array
    {
        $txn = $this->kernel()->rt->txn;
        if ($txn !== null && !$txn['in']) {
            // Its result is a record: a field named "error" is data
            return $this->kernel()->transaction->write($this->dbname, function () use ($op, $write, $none) {
                return $this->writeFirst($op, $write, $none);
            }, false);
        }
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $this->kernel()->crud->refusable($dbname, function () use ($write, $none, $dbname) {
            $limit = $this->limitCount;
            $this->limitCount = $limit === null ? 1 : min(1, $limit);
            $result = null;
            $found = false;
            try {
                $this->eachTargetSegment(function (string $dbname, ?int $segment, array $records) use ($write, &$result, &$found) {
                    foreach ($records as $key => $record) {
                        $result = $write($dbname, $segment, $key, $record);
                        $found = true;
                    }
                });
            } finally {
                $this->limitCount = $limit;
            }
            return $found || $none === null ? $result : $none($dbname);
        }, $op, null);
    }

    /**
     * Delete matching records (sort/offset/limit select which ones)
     * @return array ["n" => count]
     */
    public function delete(): array
    {
        $txn = $this->kernel()->rt->txn;
        if ($txn !== null && !$txn['in']) {
            return $this->kernel()->transaction->write($this->dbname, function () {
                return $this->delete();
            });
        }
        return $this->withWriteLock(function () {
            $n = 0;
            $this->eachTargetSegment(function (string $dbname, ?int $segment, array $records) use (&$n) {
                $n += $this->kernel()->writer->deleteSegmentRecords($dbname, $segment, $records);
            });
            return ['n' => $n];
        }, 'delete');
    }

    /**
     * Remove fields from the stored matching records (permanent): modify(['unset' => $fields]) that reports what it removed
     * @param array $fields Fields to remove ("key" can't be removed)
     * @return array ["n" => count of changed records, "fields_removed" => the fields some record held]
     */
    public function removeFields(array $fields): array
    {
        $txn = $this->kernel()->rt->txn;
        if ($txn !== null && !$txn['in']) {
            return $this->kernel()->transaction->write($this->dbname, function () use ($fields) {
                return $this->removeFields($fields);
            });
        }
        if (empty($fields)) {
            return ['n' => 0, 'fields_removed' => [], 'error' => 'No fields specified'];
        }
        $fieldsToRemove = array_values(array_filter($fields, function ($f) {
            return $f !== 'key';
        }));
        if (empty($fieldsToRemove)) {
            return ['n' => 0, 'fields_removed' => [], 'error' => 'Cannot remove reserved field: key'];
        }
        $ops = ['unset' => $fieldsToRemove];
        $crud = $this->kernel()->crud;
        $error = $crud->opsError($ops, false);
        if ($error !== null) {
            return ['n' => 0, 'fields_removed' => [], 'error' => $error];
        }
        // A refusal (the schema requires a field) answers as every refused write of the builder does
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $crud->refusable($dbname, function () use ($ops, $crud, $fieldsToRemove) {
            $n = 0;
            $removed = [];
            // Fields are removed from the stored records, never from a projected/joined result
            $this->eachTargetSegment(function (string $dbname, ?int $segment, array $records) use ($ops, $crud, $fieldsToRemove, &$n, &$removed) {
                foreach ($records as $record) {
                    foreach ($fieldsToRemove as $field) {
                        \noneDB\Internal\Query\Values::fieldValue($record, $field, $found);
                        if ($found) {
                            $removed[$field] = true;
                        }
                    }
                }
                foreach ($crud->applyOps($dbname, $segment, $records, $ops) as $key => $after) {
                    if ($after !== $records[$key]) {
                        $n++;
                    }
                }
            });
            return [
                'n' => $n,
                'fields_removed' => array_values(array_filter($fieldsToRemove, function ($f) use ($removed) {
                    return isset($removed[$f]);
                }))
            ];
        }, 'removeFields', ['n' => 0, 'fields_removed' => []]);
    }
}
}
