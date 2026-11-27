<?php

/**
 * The cost of bulkWrite() and transaction() (docs/DURABILITY.md §3.1): bulk writes of 1, 2, 10, 100 and 1200 updates
 * against the same updates as single calls and as one transaction, 100 inserts, a transaction over two databases and
 * one that only reads; in a database of one file and in a sharded one, in both durability modes (durable: Linux
 * only), each layout and mode in a process of its own. Per case: median and p95 in ms of one call, and the syncs
 * one call made (getDurability()['syncs']).
 *
 *   php tests/Performance/transaction_benchmark.php [--lib=noneDB.php] [--runs=30] [--dir=/tmp/...]
 *       [--modes=performance,durable] [--json=FILE] [--md=FILE] [--compare=FILE] [--strace]
 *
 * --lib      any build. One without transaction() (before the journal) is measured for what it has: run the script
 *            once for each build with --json, and the second time with --compare=FIRST.json: the table then has the
 *            ratio of the medians, row by row.
 * --strace   Linux with strace: the system calls of one call, for the cases listed in STRACED. A case is run N
 *            and 2N times in two processes under "strace -f -c"; the difference is what N calls cost (the set-up
 *            cancels out). Columns: all, write, read, open, sync, lock, rename+unlink, stat.
 */

const ENTRIES = [1, 2, 10, 100, 1200];
const RECORDS = 2400;
const STRACED = ['one update', 'bulkWrite of 1 update', 'transaction of 1 update', 'bulkWrite of 1200 updates', 'transaction of 1200 updates',
    'transaction over two databases (2 updates, 1 insert)', 'transaction that only reads (one find by key)', 'find by key'];

$options = ['lib' => dirname(__DIR__, 2) . '/noneDB.php', 'runs' => 30, 'dir' => sys_get_temp_dir() . '/nonedb_transaction_benchmark',
    'modes' => 'performance,durable', 'json' => null, 'md' => null, 'compare' => null, 'strace' => false, 'case' => null, 'only' => null, 'count' => 0];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--strace') {
        $options['strace'] = true;
    } elseif (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m) && array_key_exists($m[1], $options)) {
        $options[$m[1]] = $m[2];
    } else {
        fwrite(STDERR, "unknown argument $arg\n");
        exit(2);
    }
}
$runs = max(3, (int)$options['runs']);

if ($options['case'] !== null) {
    // One mode and layout, in this process
    require $options['lib'];
    [$mode, $layout] = explode(':', $options['case']);
    $dir = rtrim($options['dir'], '/') . "/$mode-$layout-" . getmypid() . '/';
    exec('rm -rf ' . escapeshellarg($dir));
    $db = new noneDB(['secretKey' => 'transaction-benchmark-0123456789abcdef', 'dbDir' => $dir, 'durability' => $mode, 'autoCreateDB' => true,
        'autoCompactThreshold' => 1000] + ($layout === 'single' ? ['shardingEnabled' => false] : ['shardingEnabled' => true, 'shardSize' => 1000]));
    $db->insert('b', array_map(function ($i) {
        return ['n' => $i, 'v' => str_repeat('x', 40)];
    }, range(0, RECORDS - 1)));
    $db->insert('ledger', ['n' => 0, 'v' => 'first']);
    $transactions = method_exists($db, 'transaction');

    /** The keys of $entries updates of run $r: spread over the whole database (1200: every second key, every shard) */
    $keys = function (int $entries, int $r): array {
        $keys = [];
        $step = intdiv(RECORDS, $entries);
        for ($i = 0; $i < $entries; $i++) {
            $keys[] = ((($r * 7 + $i * $step) % RECORDS) + RECORDS) % RECORDS;
        }
        return $keys;
    };
    $checked = function (array $result, string $what): void {
        if (isset($result['error'])) {
            fwrite(STDERR, "$what: " . $result['error'] . "\n");
            exit(1);
        }
    };
    $next = RECORDS;
    $cases = [];
    foreach (ENTRIES as $entries) {
        $unit = $entries === 1 ? 'update' : 'updates';
        $cases[$entries === 1 ? 'one update' : "$entries single updates"] = function (int $r) use ($db, $keys, $entries) {
            foreach ($keys($entries, $r) as $key) {
                $db->update('b', [['key' => $key], ['set' => ['v' => "s$r"]]]);
            }
        };
        $cases["bulkWrite of $entries $unit"] = function (int $r) use ($db, $keys, $entries, $checked) {
            $ops = [];
            foreach ($keys($entries, $r) as $key) {
                $ops[] = ['update', ['key' => $key], ['set' => ['v' => "b$r"]]];
            }
            $checked($db->bulkWrite('b', $ops), 'bulkWrite');
        };
        if ($transactions) {
            $cases["transaction of $entries $unit"] = function (int $r) use ($db, $keys, $entries) {
                $db->transaction(['b'], function ($t) use ($keys, $entries, $r) {
                    foreach ($keys($entries, $r) as $key) {
                        $t->update('b', [['key' => $key], ['set' => ['v' => "t$r"]]]);
                    }
                });
            };
        }
    }
    $cases['insert of 100 records (one call)'] = function () use ($db, &$next, $checked) {
        $records = [];
        for ($i = 0; $i < 100; $i++) {
            $records[] = ['n' => $next++, 'v' => 'i'];
        }
        $checked($db->insert('b', $records), 'insert');
    };
    $cases['bulkWrite of 100 inserts'] = function () use ($db, &$next, $checked) {
        $ops = [];
        for ($i = 0; $i < 100; $i++) {
            $ops[] = ['insert', ['n' => $next++, 'v' => 'i']];
        }
        $checked($db->bulkWrite('b', $ops), 'bulkWrite');
    };
    $cases['find by key'] = function (int $r) use ($db) {
        $db->find('b', ['key' => (($r % RECORDS) + RECORDS) % RECORDS]);
    };
    if ($transactions) {
        $cases['transaction that only reads (one find by key)'] = function (int $r) use ($db) {
            $db->transaction(['b'], function ($t) use ($r) {
                $t->find('b', ['key' => (($r % RECORDS) + RECORDS) % RECORDS]);
            });
        };
        $cases['transaction over two databases (2 updates, 1 insert)'] = function (int $r) use ($db) {
            $db->transaction(['b', 'ledger'], function ($t) use ($r) {
                $t->update('b', [['key' => (($r % RECORDS) + RECORDS) % RECORDS], ['set' => ['v' => "x$r"]]]);
                $t->update('b', [['key' => ($r + 1200) % RECORDS], ['set' => ['v' => "y$r"]]]);
                $t->insert('ledger', ['n' => $r, 'v' => 'line']);
            });
        };
    }

    if ($options['only'] !== null) {
        // --strace: one case, a number of times, nothing measured here
        if (isset($cases[$options['only']])) {
            for ($r = 0; $r < (int)$options['count']; $r++) {
                $cases[$options['only']]($r);
            }
        }
        unset($db);
        exec('rm -rf ' . escapeshellarg($dir));
        echo json_encode(isset($cases[$options['only']]));
        exit;
    }

    $result = [];
    foreach ($cases as $name => $case) {
        $count = preg_match('/\b1200\b/', $name) ? max(3, intdiv($runs, 10)) : $runs;
        $case(-1); // once before the measured calls: what a first call loads is not the cost of a call
        $times = [];
        $before = $db->getDurability()['syncs'];
        for ($r = 0; $r < $count; $r++) {
            $start = hrtime(true);
            $case($r);
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        $after = $db->getDurability()['syncs'];
        sort($times);
        $result[$name] = [round($times[intdiv($count, 2)], 3), round($times[(int)floor(0.95 * ($count - 1))], 3),
            round(($after['file'] - $before['file']) / $count, 2), round(($after['dir'] - $before['dir']) / $count, 2)];
    }
    unset($db);
    exec('rm -rf ' . escapeshellarg($dir));
    echo json_encode($result);
    exit;
}

// ---------------------------------------------------------------------- the parent: every mode and layout

$child = function (string $case, array $more = [], string $prefix = '') use ($options, $runs): string {
    $cmd = $prefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --case=' . escapeshellarg($case) . ' --runs=' . $runs
        . ' --lib=' . escapeshellarg($options['lib']) . ' --dir=' . escapeshellarg($options['dir']);
    foreach ($more as $name => $value) {
        $cmd .= " --$name=" . escapeshellarg((string)$value);
    }
    return (string)shell_exec($cmd);
};

/** The system calls of a "strace -c" summary by group: [all, write, read, open, sync, lock, rename+unlink, stat] */
$calls = function (string $summary): array {
    $groups = ['all' => 0, 'write' => 0, 'read' => 0, 'open' => 0, 'sync' => 0, 'lock' => 0, 'rename+unlink' => 0, 'stat' => 0];
    foreach (explode("\n", $summary) as $line) {
        $tokens = preg_split('/\s+/', trim($line));
        $name = end($tokens);
        if (count($tokens) < 5 || !is_numeric($tokens[0]) || !ctype_digit($tokens[3]) || $name === 'total') {
            continue;
        }
        $n = (int)$tokens[3];
        $groups['all'] += $n;
        foreach (['write' => '/^p?writev?(64)?$/', 'read' => '/^p?readv?(64)?$/', 'open' => '/^open(at)?$/', 'sync' => '/^f(data)?sync$/', 'lock' => '/^flock$/',
            'rename+unlink' => '/^(rename(at2?)?|unlink(at)?)$/', 'stat' => '/stat/'] as $group => $pattern) {
            if (preg_match($pattern, $name)) {
                $groups[$group] += $n;
            }
        }
    }
    return $groups;
};

$results = [];
$notes = [];
$traced = [];
$strace = $options['strace'] && PHP_OS_FAMILY === 'Linux' && trim((string)shell_exec('command -v strace 2>/dev/null')) !== '';
if ($options['strace'] && !$strace) {
    $notes[] = 'System calls were not counted: --strace needs Linux and strace.';
}
foreach (array_filter(array_map('trim', explode(',', (string)$options['modes']))) as $mode) {
    if ($mode === 'durable' && PHP_OS_FAMILY !== 'Linux') {
        $notes[] = 'Durable mode was not measured: it is supported on Linux only (docs/DURABILITY.md §1).';
        continue;
    }
    foreach (['single' => 'one file', 'sharded' => 'shards of 1000'] as $layout => $label) {
        $result = json_decode($child("$mode:$layout"), true);
        if (!is_array($result)) {
            fwrite(STDERR, "the run of $mode, $label failed\n");
            exit(1);
        }
        $results["$mode, $label"] = $result;
        if ($strace) {
            $n = 20;
            foreach (STRACED as $name) {
                if (!isset($result[$name])) {
                    continue;
                }
                $count = preg_match('/\b1200\b/', $name) ? 3 : $n;
                $summaries = [];
                foreach ([$count, 2 * $count] as $times) {
                    $file = rtrim($options['dir'], '/') . '/strace-' . getmypid() . '.txt';
                    @mkdir(dirname($file), 0777, true);
                    $child("$mode:$layout", ['only' => $name, 'count' => $times], 'strace -f -c -o ' . escapeshellarg($file) . ' ');
                    $summaries[] = $calls((string)@file_get_contents($file));
                    @unlink($file);
                }
                foreach ($summaries[0] as $group => $once) {
                    $traced["$mode, $label"][$name][$group] = round(($summaries[1][$group] - $once) / $count, 1);
                }
            }
        }
    }
}
if ($results === []) {
    fwrite(STDERR, implode("\n", $notes) . "\n");
    exit(2);
}

$earlier = null;
if ($options['compare'] !== null) {
    $earlier = json_decode((string)@file_get_contents($options['compare']), true);
    if (!is_array($earlier) || !isset($earlier['results'])) {
        fwrite(STDERR, "--compare: {$options['compare']} is no result of this script\n");
        exit(2);
    }
}
$library = '`' . basename($options['lib']) . '` (sha256 `' . substr(hash_file('sha256', $options['lib']), 0, 12) . '…`)';
$md = "# The cost of bulkWrite() and transaction()\n\n"
    . '- PHP ' . PHP_VERSION . ', ' . php_uname('s') . ' ' . php_uname('r') . ", library $library"
    . ($earlier !== null ? ', compared with ' . $earlier['library'] : '') . "\n"
    . '- A database of ' . RECORDS . " records; $runs calls of each case (" . max(3, intdiv($runs, 10)) . " of those with 1200 entries), after one call that is not measured."
    . " Times in ms of one call; syncs of one call (files + directories).\n"
    . "- A row of single updates is one call for each entry; the same entries as one bulkWrite() or one transaction are the rows below it.\n";
foreach ($notes as $note) {
    $md .= "- $note\n";
}
foreach ($results as $where => $result) {
    $md .= "\n## $where\n\n| Case | median | p95 | syncs |" . ($earlier !== null ? ' median ÷ earlier |' : '') . (isset($traced[$where]) ? ' system calls: all / write / read / open / sync / lock / rename+unlink / stat |' : '')
        . "\n|---|---|---|---|" . ($earlier !== null ? '---|' : '') . (isset($traced[$where]) ? '---|' : '') . "\n";
    foreach ($result as $name => [$median, $p95, $files, $dirs]) {
        $md .= "| $name | $median | $p95 | $files + $dirs |";
        if ($earlier !== null) {
            $was = $earlier['results'][$where][$name][0] ?? null;
            $md .= ' ' . ($was === null ? 'not there' : ($was > 0 ? round($median / $was, 2) . '×' : '-')) . ' |';
        }
        if (isset($traced[$where])) {
            $md .= ' ' . (isset($traced[$where][$name]) ? implode(' / ', $traced[$where][$name]) : '') . ' |';
        }
        $md .= "\n";
    }
}
echo $md;
if ($options['md'] !== null) {
    file_put_contents($options['md'], $md);
}
if ($options['json'] !== null) {
    file_put_contents($options['json'], json_encode(['library' => $library, 'php' => PHP_VERSION, 'runs' => $runs, 'results' => $results, 'systemCalls' => $traced], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
}
