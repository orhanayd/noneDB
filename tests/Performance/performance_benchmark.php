<?php

/**
 * noneDB Performance Benchmark
 * Tests all operations from 100 to 500K records
 */

require_once __DIR__ . '/../../noneDB.php';

ini_set('memory_limit', '-1');
set_time_limit(0);

// Own directory and key: the benchmark wipes its directory between sizes, never your databases
$benchDir = sys_get_temp_dir() . '/nonedb_performance_benchmark/';
if (!is_dir($benchDir)) {
    mkdir($benchDir, 0777, true);
}

// The whole directory: a database is a directory of its own ({locator}.ndb4/), and a store made again with the same
// key opens it with its old records (a store record removed under it is a damaged store: "the store record is missing")
function wipe($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
        $path = rtrim($dir, '/') . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            wipe($path . '/');
            rmdir($path);
        } else {
            unlink($path);
        }
    }
}
$db = new noneDB(['secretKey' => 'nonedb-benchmark-key-not-for-production', 'dbDir' => $benchDir]);

// Test sizes (override: php tests/Performance/performance_benchmark.php 100,1000)
$sizes = isset($argv[1]) ? array_map('intval', explode(',', $argv[1])) : [100, 1000, 10000, 50000, 100000, 500000];

// Colors
function green($t)
{
    return "\033[32m{$t}\033[0m";
}
function yellow($t)
{
    return "\033[33m{$t}\033[0m";
}
function blue($t)
{
    return "\033[34m{$t}\033[0m";
}
function cyan($t)
{
    return "\033[36m{$t}\033[0m";
}

// Format time
function formatTime($ms)
{
    if ($ms < 1) {
        return "<1 ms";
    }
    if ($ms >= 1000) {
        return round($ms / 1000, 1) . " s";
    }
    return round($ms) . " ms";
}

// Sub-millisecond times with 3 decimals
function formatFine($ms)
{
    return $ms < 1 ? number_format($ms, 3) . " ms" : formatTime($ms);
}

// Generate test record
function generateRecord($i)
{
    $cities = ['Istanbul', 'Ankara', 'Izmir', 'Bursa', 'Antalya'];
    $depts = ['IT', 'HR', 'Sales', 'Marketing', 'Finance'];
    return [
        "name" => "User" . $i,
        "email" => "user{$i}@test.com",
        "age" => 20 + ($i % 50),
        "salary" => 5000 + ($i % 10000),
        "city" => $cities[$i % 5],
        "department" => $depts[$i % 5],
        "active" => ($i % 3 !== 0)
    ];
}

echo blue("╔════════════════════════════════════════════════════════════════════╗\n");
echo blue("║                    noneDB Performance Benchmark                    ║\n");
echo blue("║         JSONL storage + index checkpoints + query planner          ║\n");
echo blue("╚════════════════════════════════════════════════════════════════════╝\n\n");

echo "PHP Version: " . PHP_VERSION . "\n";
echo "OS: " . PHP_OS . "\n\n";

$results = [
    'write' => ['insert' => [], 'update' => [], 'delete' => []],
    'read' => ['find_all' => [], 'find_key' => [], 'find_filter' => []],
    'query' => ['count' => [], 'distinct' => [], 'sum' => [], 'like' => [], 'between' => [], 'sort' => [], 'first' => [], 'exists' => []],
    'chain' => ['whereIn' => [], 'orWhere' => [], 'search' => [], 'groupBy' => [], 'select' => [], 'complex' => []],
    'key' => ['cold' => [], 'warm' => []],
    'storage' => ['size' => [], 'memory' => []]
];

foreach ($sizes as $size) {
    $dbName = "perftest-" . $size;

    echo yellow("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n");
    echo yellow("  Testing with " . number_format($size) . " records\n");
    echo yellow("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n");

    // Clean up the benchmark folder for fair benchmarking
    wipe($benchDir);
    noneDB::clearStaticCache();  // Clear static cache for accurate benchmarks
    clearstatcache(true);
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage(); // PHP 8.2+: peak memory per size
    }

    // ===== WRITE OPERATIONS =====
    echo "\n" . cyan("  Write Operations:\n");

    // INSERT
    $data = [];
    for ($i = 0; $i < $size; $i++) {
        $data[] = generateRecord($i);
    }

    $start = microtime(true);
    $db->insert($dbName, $data);
    $insertTime = (microtime(true) - $start) * 1000;
    $results['write']['insert'][$size] = $insertTime;
    echo "    insert():     " . green(formatTime($insertTime)) . "\n";

    // UPDATE
    $start = microtime(true);
    $db->update($dbName, [
        ['city' => 'Istanbul'],
        ['set' => ['region' => 'Marmara']]
    ]);
    $updateTime = (microtime(true) - $start) * 1000;
    $results['write']['update'][$size] = $updateTime;
    echo "    update():     " . green(formatTime($updateTime)) . "\n";

    // DELETE (small portion)
    $start = microtime(true);
    $db->delete($dbName, ['department' => 'HR']);
    $deleteTime = (microtime(true) - $start) * 1000;
    $results['write']['delete'][$size] = $deleteTime;
    echo "    delete():     " . green(formatTime($deleteTime)) . "\n";

    // Re-insert for read tests (clean the benchmark folder)
    wipe($benchDir);
    noneDB::clearStaticCache();
    clearstatcache(true);
    $db->insert($dbName, $data);

    // ===== READ OPERATIONS =====
    echo "\n" . cyan("  Read Operations:\n");

    // FIND ALL
    $start = microtime(true);
    $db->find($dbName, []);
    $findAllTime = (microtime(true) - $start) * 1000;
    $results['read']['find_all'][$size] = $findAllTime;
    echo "    find(all):    " . green(formatTime($findAllTime)) . "\n";

    // FIND BY KEY
    $testKey = (int)($size / 2);
    $start = microtime(true);
    $db->find($dbName, ['key' => $testKey]);
    $findKeyTime = (microtime(true) - $start) * 1000;
    $results['read']['find_key'][$size] = $findKeyTime;
    echo "    find(key):    " . green(formatTime($findKeyTime)) . "\n";

    // FIND WITH FILTER
    $start = microtime(true);
    $db->find($dbName, ['city' => 'Ankara']);
    $findFilterTime = (microtime(true) - $start) * 1000;
    $results['read']['find_filter'][$size] = $findFilterTime;
    echo "    find(filter): " . green(formatTime($findFilterTime)) . "\n";

    // KEY LOOKUP: cold (nothing cached, like the first lookup of a new process) and warm (average of 200)
    noneDB::clearStaticCache();
    $start = microtime(true);
    $db->find($dbName, ['key' => $testKey]);
    $results['key']['cold'][$size] = (microtime(true) - $start) * 1000;
    $keys = [];
    for ($k = 0; $k < 200; $k++) {
        $keys[] = ($k * 7919) % $size; // spread over every shard
    }
    foreach ($keys as $key) {
        $db->find($dbName, ['key' => $key]); // warm-up: loads each shard's index once
    }
    $start = microtime(true);
    foreach ($keys as $key) {
        $db->find($dbName, ['key' => $key]);
    }
    $results['key']['warm'][$size] = (microtime(true) - $start) * 1000 / count($keys);
    echo "    key lookup:   " . green(formatFine($results['key']['cold'][$size]) . " cold, " . formatFine($results['key']['warm'][$size]) . " warm") . "\n";

    $info = $db->getDBs($dbName);
    $results['storage']['size'][$size] = is_array($info) ? $info['size'] : '-';

    // ===== QUERY & AGGREGATION =====
    echo "\n" . cyan("  Query & Aggregation:\n");

    // COUNT
    $start = microtime(true);
    $db->count($dbName);
    $countTime = (microtime(true) - $start) * 1000;
    $results['query']['count'][$size] = $countTime;
    echo "    count():      " . green(formatTime($countTime)) . "\n";

    // DISTINCT
    $start = microtime(true);
    $db->distinct($dbName, 'city');
    $distinctTime = (microtime(true) - $start) * 1000;
    $results['query']['distinct'][$size] = $distinctTime;
    echo "    distinct():   " . green(formatTime($distinctTime)) . "\n";

    // SUM
    $start = microtime(true);
    $db->sum($dbName, 'salary');
    $sumTime = (microtime(true) - $start) * 1000;
    $results['query']['sum'][$size] = $sumTime;
    echo "    sum():        " . green(formatTime($sumTime)) . "\n";

    // LIKE
    $start = microtime(true);
    $db->query($dbName)->like('name', '^User1')->get();
    $likeTime = (microtime(true) - $start) * 1000;
    $results['query']['like'][$size] = $likeTime;
    echo "    like():       " . green(formatTime($likeTime)) . "\n";

    // BETWEEN
    $start = microtime(true);
    $db->query($dbName)->between('age', 25, 35)->get();
    $betweenTime = (microtime(true) - $start) * 1000;
    $results['query']['between'][$size] = $betweenTime;
    echo "    between():    " . green(formatTime($betweenTime)) . "\n";

    // SORT
    $start = microtime(true);
    $db->query($dbName)->sort('salary', 'desc')->limit(100)->get();
    $sortTime = (microtime(true) - $start) * 1000;
    $results['query']['sort'][$size] = $sortTime;
    echo "    sort():       " . green(formatTime($sortTime)) . "\n";

    // FIRST
    $start = microtime(true);
    $db->query($dbName)->where(['city' => 'Izmir'])->first();
    $firstTime = (microtime(true) - $start) * 1000;
    $results['query']['first'][$size] = $firstTime;
    echo "    first():      " . green(formatTime($firstTime)) . "\n";

    // EXISTS
    $start = microtime(true);
    $db->query($dbName)->where(['city' => 'Bursa'])->exists();
    $existsTime = (microtime(true) - $start) * 1000;
    $results['query']['exists'][$size] = $existsTime;
    echo "    exists():     " . green(formatTime($existsTime)) . "\n";

    // ===== METHOD CHAINING =====
    echo "\n" . cyan("  Method Chaining:\n");

    // WHEREIN
    $start = microtime(true);
    $db->query($dbName)->whereIn('city', ['Istanbul', 'Ankara'])->get();
    $whereInTime = (microtime(true) - $start) * 1000;
    $results['chain']['whereIn'][$size] = $whereInTime;
    echo "    whereIn():    " . green(formatTime($whereInTime)) . "\n";

    // ORWHERE
    $start = microtime(true);
    $db->query($dbName)->where(['city' => 'Istanbul'])->orWhere(['city' => 'Ankara'])->get();
    $orWhereTime = (microtime(true) - $start) * 1000;
    $results['chain']['orWhere'][$size] = $orWhereTime;
    echo "    orWhere():    " . green(formatTime($orWhereTime)) . "\n";

    // SEARCH
    $start = microtime(true);
    $db->query($dbName)->search('User1', ['name', 'email'])->get();
    $searchTime = (microtime(true) - $start) * 1000;
    $results['chain']['search'][$size] = $searchTime;
    echo "    search():     " . green(formatTime($searchTime)) . "\n";

    // GROUPBY
    $start = microtime(true);
    $db->query($dbName)->groupBy('department')->get();
    $groupByTime = (microtime(true) - $start) * 1000;
    $results['chain']['groupBy'][$size] = $groupByTime;
    echo "    groupBy():    " . green(formatTime($groupByTime)) . "\n";

    // SELECT
    $start = microtime(true);
    $db->query($dbName)->select(['name', 'email', 'city'])->get();
    $selectTime = (microtime(true) - $start) * 1000;
    $results['chain']['select'][$size] = $selectTime;
    echo "    select():     " . green(formatTime($selectTime)) . "\n";

    // COMPLEX CHAIN
    $start = microtime(true);
    $db->query($dbName)
        ->where(['active' => true])
        ->whereIn('city', ['Istanbul', 'Ankara'])
        ->between('age', 25, 40)
        ->select(['name', 'city', 'salary'])
        ->sort('salary', 'desc')
        ->limit(50)
        ->get();
    $complexTime = (microtime(true) - $start) * 1000;
    $results['chain']['complex'][$size] = $complexTime;
    echo "    complex:      " . green(formatTime($complexTime)) . "\n";

    $results['storage']['memory'][$size] = memory_get_peak_usage(true);


    echo "\n";
}

// ===== PRINT MARKDOWN TABLES =====
echo blue("\n╔════════════════════════════════════════════════════════════════════╗\n");
echo blue("║                    MARKDOWN TABLES FOR README                       ║\n");
echo blue("╚════════════════════════════════════════════════════════════════════╝\n\n");

function printTable($title, $data, $sizes)
{
    echo "### {$title}\n";
    echo "| Operation |";
    foreach ($sizes as $s) {
        $label = $s >= 1000 ? ($s / 1000) . "K" : $s;
        echo " {$label} |";
    }
    echo "\n|-----------|";
    foreach ($sizes as $s) {
        echo "-----|";
    }
    echo "\n";

    foreach ($data as $op => $times) {
        echo "| {$op} |";
        foreach ($sizes as $s) {
            $t = isset($times[$s]) ? formatTime($times[$s]) : "-";
            echo " {$t} |";
        }
        echo "\n";
    }
    echo "\n";
}

printTable("Write Operations", $results['write'], $sizes);
printTable("Read Operations", $results['read'], $sizes);
printTable("Query & Aggregation", $results['query'], $sizes);
printTable("Method Chaining", $results['chain'], $sizes);

echo "### Key Lookup\n| Records | Cold (first access) | Warm (cached) |\n|---------|-----|-----|\n";
foreach ($sizes as $s) {
    echo "| " . number_format($s) . " | " . formatFine($results['key']['cold'][$s]) . " | " . formatFine($results['key']['warm'][$s]) . " |\n";
}
echo "\n### Storage & Memory\n| Records | Data Size | Peak Memory (incl. generated data) |\n|---------|-----|-----|\n";
foreach ($sizes as $s) {
    echo "| " . number_format($s) . " | " . $results['storage']['size'][$s] . " | " . round($results['storage']['memory'][$s] / 1048576) . " MB |\n";
}
echo "\n";

// Remove the benchmark's own directory: the store and its databases
\noneDB::clearStaticCache();
wipe($benchDir);
@rmdir($benchDir);

echo green("\nBenchmark completed!\n");
