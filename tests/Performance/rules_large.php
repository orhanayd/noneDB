<?php

/**
 * The cost of rules on a large database (docs/PERFORMANCE.md): setRules() with a unique rule (it checks every
 * existing value), inserts that check it, and purgeExpired() of half the records, each with its time and its peak
 * memory, in PHP's default memory_limit of 128 MB.
 *
 *   php tests/Performance/rules_large.php [--lib=noneDB.php] [--total=1000000] [--shard-size=10000] [--work=DIR]
 *
 * Data (deterministic): record j has email "uj@example.com" (unique), exp = now - 100 for odd j (expired) and
 * now + 3600 for even j, g = j % 100. Results as a Markdown table on stdout.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$options = getopt('', ['lib:', 'total:', 'shard-size:', 'work:']);
$lib = $options['lib'] ?? __DIR__ . '/../../noneDB.php';
$total = (int)($options['total'] ?? 1000000);
$shardSize = (int)($options['shard-size'] ?? 10000);
$work = rtrim($options['work'] ?? sys_get_temp_dir(), '/') . '/nonedb_rules_large_' . getmypid() . '/';
require $lib;

$db = new noneDB(['secretKey' => 'rules-large-0123456789abcdef0123456789abcdef', 'dbDir' => $work, 'autoCreateDB' => true,
    'shardSize' => $shardSize]);
$now = time();
$rows = [];
$measure = function (string $what, callable $fn) use (&$rows) {
    gc_collect_cycles();
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage(); // PHP 8.2+; on 8.1 the peaks add up
    }
    $base = memory_get_usage();
    $start = hrtime(true);
    $result = $fn();
    $rows[] = [$what, (hrtime(true) - $start) / 1e9, (memory_get_peak_usage() - $base) / 1048576, $result];
};

$measure("insert $total records (batches of 20,000)", function () use ($db, $total, $now) {
    for ($j = 0; $j < $total; $j += 20000) {
        $batch = [];
        for ($k = $j; $k < min($total, $j + 20000); $k++) {
            $batch[] = ['email' => "u$k@example.com", 'exp' => $k % 2 ? $now - 100 : $now + 3600, 'g' => $k % 100];
        }
        $db->insert('big', $batch);
    }
    return $db->count('big');
});
$measure("setRules unique email (checks $total values)", function () use ($db) {
    return json_encode($db->setRules('big', ['unique' => ['email']]));
});
$measure('1000 inserts of one new record each (unique checked)', function () use ($db) {
    for ($i = 0; $i < 1000; $i++) {
        $db->insert('big', ['email' => 'n' . $i . '@example.com', 'exp' => 0, 'g' => 0]);
    }
    return $db->count('big');
});
$measure('1000 inserts of a duplicate (refused)', function () use ($db, $total) {
    $refused = 0;
    $step = max(1, intdiv($total, 1000));
    for ($i = 0; $i < 1000; $i++) {
        $refused += isset($db->insert('big', ['email' => 'u' . (($i * $step) % $total) . '@example.com'])['error']) ? 1 : 0;
    }
    return "$refused refused";
});
$measure('setRules unique email + ttl exp (no purge yet)', function () use ($db) {
    return json_encode($db->setRules('big', ['unique' => ['email'], 'ttl' => ['field' => 'exp', 'seconds' => 0]]));
});
$measure('purgeExpired (half the records)', function () use ($db) {
    return json_encode($db->purgeExpired('big'));
});
$measure('count after', function () use ($db) {
    return $db->count('big');
});

echo "noneDB rules on $total records (shards of $shardSize), PHP " . PHP_VERSION . ', memory_limit ' . ini_get('memory_limit') . "\n";
echo 'Library: ' . realpath($lib) . "\n\n";
echo "| Step | Seconds | Peak MiB above the start | Result |\n|---|---|---|---|\n";
foreach ($rows as [$what, $seconds, $mib, $result]) {
    printf("| %s | %.2f | %.1f | %s |\n", $what, $seconds, $mib, $result);
}

// Remove the databases
$remove = function (string $dir) use (&$remove) {
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
        $path = $dir . '/' . $entry;
        is_dir($path) && !is_link($path) ? $remove($path) : unlink($path);
    }
    rmdir($dir);
};
$remove(rtrim($work, '/'));
