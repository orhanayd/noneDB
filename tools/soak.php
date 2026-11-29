<?php

/**
 * noneDB soak test: hours of work by several processes, verified by a process of its own.
 *
 *   php tools/soak.php run --out=DIR [--hours=24] [--writers=4] [--cap=2500] [--readers=2] [--big=2000000] [--verify-minutes=10]
 *                          [--kill-seconds=10,90] [--memory=128M] [--cache=16777216] [--lib=noneDB.php]
 *                          [--tool=noneDB-migrate.php] [--seed=N]
 *                          [--tx-writers=2] [--tx-cap=1500] [--tx-kill-ms=200,800] [--tx-chase=0.5]
 *   php tools/soak.php self-check --out=DIR    the verifier finds a lost write, a changed value, a phantom record; a writer
 *                                              keeps off the ids of its unfinished operations
 *
 * What runs (each in a PHP process of its own, `memory_limit` --memory, `cacheMemoryLimit` --cache):
 * - writers: CRUD on the database "crud" (shards of 1000 keys), each on records of its own (`w`, `id`; at most --cap). Every
 *   operation is journaled before it starts (B) and after it returned (A) or threw (F), so the expected state is
 *   known whatever happens. Each writer also reads its own records back and compares them;
 * - readers: random key and field-index reads over the database "big" (--big records, shards of 100 000), every
 *   record checked against the function it was made from;
 * - a big writer: updates of random keys of "big" (the field `u` only), with compaction now and then: repeated
 *   checkpoints and compactions on large data;
 * - the supervisor kills a random process with SIGKILL every --kill-seconds (a random interval) and starts it
 *   again. Every --verify-minutes it pauses the workers (they finish their operation and wait) and starts the
 *   verifier, a separate process:
 *     - checkIntegrity() of both databases;
 *     - "crud" equal to the state the journals prove; an operation a kill interrupted must have been applied
 *       completely or not at all, and the verifier records which;
 *     - "big" still holds every record, unchanged except `u` (a sample, the whole database every 6th time);
 *     - a backup of "crud" restored into a store of its own holds the same records;
 *   and every 3rd time a migration of a noneDB 3.x/2.x/1.x fixture, killed at a random moment, run again to its
 *   end, compared with what the old release itself returned, then restored byte for byte.
 * - transaction writers (--tx-writers, when the library has transaction()): each has two databases of its own, "txaN"
 *   in one file and "txbN" in shards of 200 keys. A transaction inserts, updates and deletes records in both and
 *   raises a counter in each by the same amount; one in ten throws at its end. It is journaled as the writers'
 *   operations are, with one more line from inside the callback, after its first write. The supervisor kills a
 *   transaction writer every --tx-kill-ms and reads from its journal and from the databases' LOCK files (state
 *   record with "m", an open header: docs/STORAGE_FORMAT.md §4.2.1) whether the kill fell inside a transaction and
 *   left it pending. With the chance --tx-chase it then kills the process it started again a second time, at the
 *   moment that process runs the recovery in its first session (the delay follows what the kills before it hit).
 *   The verifier counts every transaction all or nothing over both databases: one that is there in part is an error,
 *   and so are counters that differ. The report gives the kills that fell inside a transaction (the aim of a run of
 *   half an hour: 1000) and inside a recovery (100), reached or not.
 *
 *   The run of 30 minutes for transactions:
 *   php tools/soak.php run --out=DIR --hours=0.5 --verify-minutes=5 --big=200000 --tx-writers=3
 *
 * Any difference is an error; the report (soak.md, soak.json in --out) says FAILED when there is one.
 */

const CRUD = 'crud';
const BIG = 'big';
const TXA = 'txa';
const TXB = 'txb';
const FIXTURES = ['1.4-basic', '2.0-sharded', '2.3-sharded-buffered', '3.0-sharded-field-index', '3.1-field-index', '3.2-two-databases'];

/** What a transaction writer throws at the end of a transaction that is to be taken back */
final class SoakAbort extends \Exception
{
}

$args = array_slice($argv, 1);
$mode = array_shift($args) ?? '';
$options = [];
foreach ($args as $arg) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z-]+)$/', $arg, $m)) {
        $options[$m[1]] = true;
    }
}

function root(): string
{
    return dirname(__DIR__);
}

function fail(string $message): void
{
    fwrite(STDERR, "soak: $message\n");
    exit(2);
}

/** Append one JSON line (flushed: a killed process loses at most the line it was writing, which no reader trusts) */
function appendLine(string $file, array $data): void
{
    $fp = fopen($file, 'ab');
    fwrite($fp, json_encode($data, JSON_UNESCAPED_SLASHES) . "\n");
    fflush($fp);
    fclose($fp);
}

/**
 * The lines of a file, one at a time, as text: a journal grows between two compactions (a fast machine writes some
 * megabytes a minute to a transaction writer's), and neither the file nor its decoded lines are held at once
 */
function eachLine(string $file): Generator
{
    if (!is_file($file)) {
        return;
    }
    $fp = fopen($file, 'rb');
    try {
        while (($line = fgets($fp)) !== false) {
            $line = rtrim($line, "\n");
            if ($line !== '') {
                yield $line;
            }
        }
    } finally {
        fclose($fp);
    }
}

/** Complete JSON lines of a file */
function readLines(string $file): array
{
    $lines = [];
    foreach (eachLine($file) as $line) {
        if (($data = json_decode($line, true)) !== null) {
            $lines[] = $data;
        }
    }
    return $lines;
}

function removeTree(string $dir): void
{
    if (is_dir($dir)) {
        exec('rm -rf ' . escapeshellarg($dir));
    }
}

function copyTree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    foreach (scandir($from) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            is_dir("$from/$entry") ? copyTree("$from/$entry", "$to/$entry") : copy("$from/$entry", "$to/$entry");
        }
    }
}

/** Every file under $dir: relative path => sha256 */
function snapshot(string $dir): array
{
    $files = [];
    $walk = function (string $path, string $rel) use (&$walk, &$files): void {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir("$path/$entry") ? $walk("$path/$entry", "$rel$entry/") : $files["$rel$entry"] = hash_file('sha256', "$path/$entry");
        }
    };
    $walk(rtrim($dir, '/'), '');
    ksort($files);
    return $files;
}

/** The record "big" holds for key $i (`u` excepted: the big writer changes it) */
function bigRecord(int $i): array
{
    return ['i' => $i, 'h' => crc32("big$i"), 'g' => 'g' . ($i % 1000), 'u' => 0];
}

/** Settings of every process of a run (env: SOAK_WORK, SOAK_SECRET, SOAK_CACHE) */
function engine(array $more = []): noneDB
{
    return new noneDB($more + ['secretKey' => getenv('SOAK_SECRET'), 'dbDir' => getenv('SOAK_WORK') . '/store/',
        'cacheMemoryLimit' => (int)getenv('SOAK_CACHE'), 'lockTimeout' => 30]);
}

/** Wait while the supervisor pauses the workers (between two operations: no operation is under way) */
function paused(string $name): void
{
    $work = getenv('SOAK_WORK');
    while (is_file("$work/pause")) {
        touch("$work/paused.$name");
        usleep(50000);
    }
    @unlink("$work/paused.$name");
}

/** A read or a compaction of a worker: a lock timeout under contention is counted, any other failure reported */
function attempt(string $name, array &$ops, callable $fn): void
{
    try {
        $fn();
    } catch (\RuntimeException $e) {
        if ($e->getCode() === noneDB::LOCK_FAILED) {
            $ops['lockTimeouts'] = ($ops['lockTimeouts'] ?? 0) + 1;
            return;
        }
        workerError($name, get_class($e) . ' ' . $e->getCode() . ': ' . $e->getMessage());
    }
}

function workerStats(string $name, array $ops, noneDB $db, float &$lastStats, int $every = 10): void
{
    if (microtime(true) - $lastStats < $every) {
        return;
    }
    $lastStats = microtime(true);
    $metrics = $db->getMetrics()['process'];
    // Counters of this process since it started (a restarted worker starts again at 0): the report sums the processes
    appendLine(getenv('SOAK_WORK') . "/stats.$name.jsonl", ['t' => time(), 'pid' => getmypid(), 'ops' => $ops, 'peak' => memory_get_peak_usage(),
        'evictions' => $metrics['indexCache']['evictions'], 'misses' => $metrics['indexCache']['misses'], 'hits' => $metrics['indexCache']['hits'],
        'compactions' => $metrics['compactions']['count'], 'checkpoints' => $metrics['checkpoints']['written']]);
}

/** An error a worker found (at most 100 lines per process: a failure that repeats on every operation stays readable) */
function workerError(string $name, string $message): void
{
    static $written = 0;
    if (++$written <= 100) {
        appendLine(getenv('SOAK_WORK') . '/errors.jsonl', ['t' => time(), 'who' => $name, 'error' => $message]);
    }
}

// ---------------------------------------------------------------------------------------------- the journal

/**
 * A writer's journal replayed: [records => id => value (proven), unknown => id => true (an operation not proven
 * applied or not), nextId, nextSeq, pending => seq => op]. Resolutions (R lines, written by the verifier while the
 * writer waits) settle pending operations.
 */
function replayJournal(string $file): array
{
    $ops = [];
    $done = [];
    $records = [];
    $nextId = 0;
    $nextSeq = 0;
    foreach (eachLine($file) as $text) {
        if (($line = json_decode($text, true)) === null) {
            continue;
        }
        if ($line['t'] === 'S') {
            // the state the verifier proved and wrote in place of the lines before it (compactJournal())
            $records = $line['records'];
            $nextId = $line['nextId'];
            $nextSeq = $line['nextSeq'];
        } elseif ($line['t'] === 'B') {
            $ops[$line['seq']] = $text; // decoded again when it is applied: the text is a fraction of the arrays
        } elseif ($line['t'] === 'A') {
            $done[$line['seq']] = 'applied';
        } elseif ($line['t'] === 'F') {
            // a failure before the commit point leaves nothing; OUTCOME_UNKNOWN (3301) may have committed
            $done[$line['seq']] = $line['code'] === 3301 ? null : 'not';
        } elseif ($line['t'] === 'R') {
            $done[$line['seq']] = $line['applied'] ? 'applied' : 'not';
        }
    }
    ksort($ops);
    $unknown = [];
    $pending = [];
    foreach ($ops as $seq => $text) {
        $op = json_decode($text, true);
        $nextSeq = $seq + 1;
        foreach ($op['ids'] as $id) {
            $nextId = max($nextId, $id + 1);
        }
        $state = $done[$seq] ?? null;
        if ($state === null) {
            $pending[$seq] = $op;
            foreach ($op['ids'] as $id) {
                $unknown[$id] = true;
                unset($records[$id]);
            }
            continue;
        }
        if ($state === 'not') {
            continue;
        }
        foreach ($op['ids'] as $n => $id) {
            if ($op['op'] === 'delete') {
                unset($records[$id]);
            } elseif ($op['op'] === 'update') {
                if (array_key_exists($id, $records)) {
                    $records[$id] = $op['values'][$n];
                }
            } else {
                $records[$id] = $op['values'][$n];
            }
        }
    }
    return ['records' => $records, 'unknown' => $unknown, 'nextId' => $nextId, 'nextSeq' => $nextSeq, 'pending' => $pending];
}

/**
 * Replace a journal whose operations are all settled by one S line holding its state (the writer is paused): the
 * journals stay small and quick to replay over a day. Written to a temp file and renamed: a kill leaves either one.
 */
function compactJournal(string $file): void
{
    $state = replayJournal($file);
    if (!empty($state['pending'])) {
        return;
    }
    $line = json_encode(['t' => 'S', 'records' => (object)$state['records'], 'nextId' => $state['nextId'], 'nextSeq' => $state['nextSeq']], JSON_UNESCAPED_SLASHES);
    file_put_contents("$file.new", $line . "\n");
    rename("$file.new", $file);
}

// ---------------------------------------------------------------------------------------------- the workers

/**
 * A writer of "crud": inserts (1 to 20 records, while it holds fewer than $cap), updates, deletes, reads its own records
 * back, counts them, compacts now and then; every write journaled before it starts and after it returned
 */
function writerMain(string $name, int $w, int $cap): void
{
    $work = getenv('SOAK_WORK');
    $journal = "$work/journal.$name.jsonl";
    $state = replayJournal($journal);
    $records = $state['records'];
    $unknown = $state['unknown'];
    $nextId = $state['nextId'];
    $seq = $state['nextSeq'];
    $db = engine(['shardSize' => 1000]);
    $ops = ['insert' => 0, 'update' => 0, 'delete' => 0, 'read' => 0, 'count' => 0, 'compact' => 0, 'failed' => 0];
    $lastStats = 0.0;
    while (true) {
        if (is_file("$work/pause")) {
            paused($name);
            // what the verifier settled while this writer waited
            $state = replayJournal($journal);
            $records = $state['records'];
            $unknown = $state['unknown'];
        }
        $known = array_keys($records);
        $roll = mt_rand(1, 100);
        $op = null;
        if (($roll <= 40 && count($known) < $cap) || count($known) < 20) {
            $n = mt_rand(1, 20);
            $ids = range($nextId, $nextId + $n - 1);
            $nextId += $n;
            $values = array_map(function () {
                return bin2hex(random_bytes(mt_rand(4, 40)));
            }, $ids);
            $op = ['op' => 'insert', 'ids' => $ids, 'values' => $values];
        } elseif ($roll <= 40 || ($roll > 65 && $roll <= 80)) {
            $id = $known[array_rand($known)];
            $op = ['op' => 'delete', 'ids' => [$id], 'values' => [null]];
        } elseif ($roll <= 65) {
            $id = $known[array_rand($known)];
            $op = ['op' => 'update', 'ids' => [$id], 'values' => [bin2hex(random_bytes(mt_rand(4, 40)))]];
        } elseif ($roll <= 95) {
            $id = $known[array_rand($known)];
            attempt($name, $ops, function () use ($db, $w, $id, $records, $name, &$ops) {
                $found = $db->find(CRUD, ['w' => $w, 'id' => $id]);
                $ops['read']++;
                if (count($found) !== 1 || $found[0]['v'] !== $records[$id]) {
                    workerError($name, "read-your-writes: id $id is " . json_encode($found) . ', expected ' . json_encode($records[$id]));
                }
            });
        } elseif ($roll <= 99) {
            if (empty($unknown)) {
                attempt($name, $ops, function () use ($db, $w, $records, $name, &$ops) {
                    $count = $db->count(CRUD, ['w' => $w]);
                    $ops['count']++;
                    if ($count !== count($records)) {
                        workerError($name, "count of its records: $count, expected " . count($records));
                    }
                });
            }
        } else {
            attempt($name, $ops, function () use ($db, &$ops) {
                $db->compact(CRUD);
                $ops['compact']++;
            });
        }
        if ($op !== null) {
            appendLine($journal, ['t' => 'B', 'seq' => $seq] + $op);
            try {
                if ($op['op'] === 'insert') {
                    $rows = [];
                    foreach ($op['ids'] as $n => $id) {
                        $rows[] = ['w' => $w, 'id' => $id, 'v' => $op['values'][$n]];
                    }
                    $result = $db->insert(CRUD, count($rows) === 1 ? $rows[0] : $rows);
                    if (($result['n'] ?? 0) !== count($rows)) {
                        workerError($name, 'insert returned ' . json_encode($result));
                    }
                    foreach ($op['ids'] as $n => $id) {
                        $records[$id] = $op['values'][$n];
                    }
                } elseif ($op['op'] === 'update') {
                    $result = $db->update(CRUD, [['w' => $w, 'id' => $op['ids'][0]], ['set' => ['v' => $op['values'][0]]]]);
                    if (($result['n'] ?? 0) !== 1) {
                        workerError($name, "update of id {$op['ids'][0]} returned " . json_encode($result));
                    }
                    $records[$op['ids'][0]] = $op['values'][0];
                } else {
                    $result = $db->delete(CRUD, ['w' => $w, 'id' => $op['ids'][0]]);
                    if (($result['n'] ?? 0) !== 1) {
                        workerError($name, "delete of id {$op['ids'][0]} returned " . json_encode($result));
                    }
                    unset($records[$op['ids'][0]]);
                }
                appendLine($journal, ['t' => 'A', 'seq' => $seq]);
                $ops[$op['op']]++;
            } catch (\RuntimeException $e) {
                appendLine($journal, ['t' => 'F', 'seq' => $seq, 'code' => $e->getCode(), 'message' => $e->getMessage()]);
                $ops['failed']++;
                if ($e->getCode() === noneDB::OUTCOME_UNKNOWN) {
                    foreach ($op['ids'] as $id) {
                        $unknown[$id] = true;
                        unset($records[$id]);
                    }
                }
                if ($e->getCode() !== noneDB::LOCK_FAILED) {
                    workerError($name, get_class($e) . ' ' . $e->getCode() . ': ' . $e->getMessage());
                }
            }
            $seq++;
        }
        workerStats($name, $ops, $db, $lastStats);
    }
}

/** A reader of "big": random keys, now and then a group by the field index and a count; every record checked */
function readerMain(string $name, int $big): void
{
    $db = engine();
    $ops = ['key' => 0, 'group' => 0, 'count' => 0];
    $lastStats = 0.0;
    while (true) {
        paused($name);
        $roll = mt_rand(1, 1000);
        attempt($name, $ops, function () use ($db, $big, $roll, $name, &$ops) {
            if ($roll <= 990) {
                $i = mt_rand(0, $big - 1);
                $found = $db->find(BIG, ['key' => $i]);
                $ops['key']++;
                if (count($found) !== 1 || $found[0]['key'] !== $i || array_diff_key($found[0], ['u' => 0, 'key' => 0]) !== array_diff_key(bigRecord($i), ['u' => 0])) {
                    workerError($name, "big key $i: " . json_encode($found));
                }
            } elseif ($roll <= 999) {
                $g = mt_rand(0, 999);
                $found = $db->find(BIG, ['g' => "g$g"]);
                $ops['group']++;
                if (count($found) !== intdiv($big - 1 - $g, 1000) + 1) {
                    workerError($name, "big group g$g: " . count($found) . ' records');
                }
                foreach ($found as $record) {
                    if ($record['i'] % 1000 !== $g || $record['h'] !== crc32('big' . $record['i'])) {
                        workerError($name, "big group g$g holds " . json_encode($record));
                        break;
                    }
                }
            } else {
                $ops['count']++;
                if (($count = $db->count(BIG)) !== $big) {
                    workerError($name, "count of big: $count");
                }
            }
        });
        workerStats($name, $ops, $db, $lastStats);
    }
}

/** The writer of "big": updates of the field `u` of random keys, a compaction by chance (1 in 50 000 per update) */
function bigWriterMain(string $name, int $big): void
{
    $db = engine();
    $ops = ['update' => 0, 'compact' => 0];
    $lastStats = 0.0;
    while (true) {
        paused($name);
        attempt($name, $ops, function () use ($db, $big, $name, &$ops) {
            $i = mt_rand(0, $big - 1);
            $result = $db->update(BIG, [['key' => $i], ['set' => ['u' => mt_rand(1, PHP_INT_MAX)]]]);
            $ops['update']++;
            if (($result['n'] ?? 0) !== 1) {
                workerError($name, "update of big key $i returned " . json_encode($result));
            }
            // by chance, not by this process's count: a kill starts that again, and at 128M a process seldom reaches it
            if (mt_rand(1, 50000) === 1) {
                $db->compact(BIG);
                $ops['compact']++;
            }
        });
        workerStats($name, $ops, $db, $lastStats);
    }
}


// ---------------------------------------------------------------------------------------------- transactions

/** The complete JSON lines within the last $bytes of a file (the journal of a killed process is read from its end) */
function tailLines(string $file, int $bytes = 524288): array
{
    clearstatcache(true, $file);
    if (!is_file($file)) {
        return [];
    }
    $size = filesize($file);
    $fp = fopen($file, 'rb');
    fseek($fp, max(0, $size - $bytes));
    $rows = explode("\n", (string)stream_get_contents($fp));
    fclose($fp);
    if ($size > $bytes) {
        array_shift($rows); // cut somewhere
    }
    $lines = [];
    foreach ($rows as $row) {
        if ($row !== '' && ($data = json_decode($row, true)) !== null) {
            $lines[] = $data;
        }
    }
    return $lines;
}

/**
 * A transaction writer's journal replayed: [records => side ("a", "b") => id => value, counter (what the applied
 * transactions added to each database's counter), unknown => side => id => true, nextId, nextSeq, pending => seq =>
 * transaction]. A transaction (B: its writes in both databases, the amount for the counters) was applied (A), was
 * not (F; OUTCOME_UNKNOWN leaves it open), or waits for the verifier (R).
 */
function replayTxJournal(string $file): array
{
    $ops = [];
    $done = [];
    $records = ['a' => [], 'b' => []];
    $counter = 0;
    $nextId = 1;
    $nextSeq = 0;
    foreach (eachLine($file) as $text) {
        if (($line = json_decode($text, true)) === null) {
            continue;
        }
        if ($line['t'] === 'S') {
            $records = ['a' => $line['a'], 'b' => $line['b']];
            $counter = $line['counter'];
            $nextId = $line['nextId'];
            $nextSeq = $line['nextSeq'];
        } elseif ($line['t'] === 'B') {
            $ops[$line['seq']] = $text; // as in replayJournal()
        } elseif ($line['t'] === 'A') {
            $done[$line['seq']] = 'applied';
        } elseif ($line['t'] === 'F') {
            $done[$line['seq']] = $line['code'] === 3301 ? null : 'not';
        } elseif ($line['t'] === 'R') {
            $done[$line['seq']] = $line['applied'] ? 'applied' : 'not';
        }
    }
    ksort($ops);
    $unknown = ['a' => [], 'b' => []];
    $pending = [];
    foreach ($ops as $seq => $text) {
        $op = json_decode($text, true);
        $nextSeq = $seq + 1;
        $state = $done[$seq] ?? null;
        foreach ($op['writes'] as $write) {
            foreach ($write['ids'] as $n => $id) {
                $nextId = max($nextId, $id + 1);
                if ($state === null) {
                    $unknown[$write['db']][$id] = true;
                    unset($records[$write['db']][$id]);
                } elseif ($state === 'applied' && $write['kind'] === 'delete') {
                    unset($records[$write['db']][$id]);
                } elseif ($state === 'applied') {
                    $records[$write['db']][$id] = $write['values'][$n];
                }
            }
        }
        if ($state === null) {
            $pending[$seq] = $op;
        } elseif ($state === 'applied') {
            $counter += $op['delta'];
        }
    }
    return ['records' => $records, 'counter' => $counter, 'unknown' => $unknown, 'nextId' => $nextId, 'nextSeq' => $nextSeq, 'pending' => $pending];
}

/** As compactJournal(): a transaction journal with nothing pending becomes one S line */
function compactTxJournal(string $file): void
{
    $state = replayTxJournal($file);
    if (!empty($state['pending'])) {
        return;
    }
    $line = json_encode(['t' => 'S', 'a' => (object)$state['records']['a'], 'b' => (object)$state['records']['b'], 'counter' => $state['counter'],
        'nextId' => $state['nextId'], 'nextSeq' => $state['nextSeq']], JSON_UNESCAPED_SLASHES);
    file_put_contents("$file.new", $line . "\n");
    rename("$file.new", $file);
}

/**
 * A transaction writer's journal of about $bytes, in the lines txWriterMain() writes (P at a start, B, then A or F; the
 * last transaction left open), and the state it proves, kept here as the lines are written (never by replaying them):
 * what replayTxJournal() has to give back. In the shape stateDigest() gives it.
 */
function longTxJournal(string $file, int $bytes): array
{
    $fp = fopen($file, 'wb');
    $records = ['a' => [], 'b' => []];
    $unknown = ['a' => [], 'b' => []];
    $counter = 0;
    $nextId = 1;
    $seq = 0;
    $written = 0;
    $value = function () {
        return bin2hex(random_bytes(mt_rand(4, 40)));
    };
    $put = function (array $line) use ($fp, &$written) {
        $text = json_encode($line, JSON_UNESCAPED_SLASHES) . "\n";
        fwrite($fp, $text);
        $written += strlen($text);
    };
    while (true) {
        if ($seq % 50 === 0) {
            $put(['t' => 'P', 'phase' => 'start', 'pid' => 1000 + $seq]);
        }
        $writes = [];
        $used = ['a' => [], 'b' => []];
        for ($i = mt_rand(1, 6); $i > 0; $i--) {
            $db = mt_rand(0, 1) === 0 ? 'a' : 'b';
            $free = array_keys(array_diff_key($records[$db], $used[$db]));
            if (count($records[$db]) < 1500 && (mt_rand(1, 3) === 1 || $free === [])) {
                $ids = range($nextId, $nextId + mt_rand(1, 7) - 1);
                $nextId += count($ids);
                $writes[] = ['db' => $db, 'kind' => 'insert', 'ids' => $ids, 'values' => array_map($value, $ids)];
            } elseif ($free !== []) {
                shuffle($free);
                $ids = array_slice($free, 0, mt_rand(1, 3));
                $kind = mt_rand(1, 4) === 1 ? 'delete' : 'update';
                $writes[] = ['db' => $db, 'kind' => $kind, 'ids' => $ids, 'values' => $kind === 'delete' ? array_fill(0, count($ids), null) : array_map($value, $ids)];
            } else {
                continue;
            }
            foreach (end($writes)['ids'] as $id) {
                $used[$db][$id] = true;
            }
        }
        if ($writes === []) {
            continue;
        }
        $delta = mt_rand(-5, 5);
        $put(['t' => 'B', 'seq' => $seq, 'writes' => $writes, 'delta' => $delta]);
        if ($written >= $bytes) {
            // the last one open: its records are not known, the counter not raised
            foreach ($writes as $write) {
                foreach ($write['ids'] as $id) {
                    $unknown[$write['db']][$id] = true;
                    unset($records[$write['db']][$id]);
                }
            }
            fclose($fp);
            return stateDigest(['records' => $records, 'counter' => $counter, 'unknown' => $unknown, 'nextId' => $nextId, 'nextSeq' => $seq + 1, 'pending' => [$seq => true]]);
        }
        if (mt_rand(1, 10) === 1) {
            $put(['t' => 'F', 'seq' => $seq, 'code' => 3312]);
        } else {
            $put(['t' => 'A', 'seq' => $seq]);
            foreach ($writes as $write) {
                foreach ($write['ids'] as $n => $id) {
                    if ($write['kind'] === 'delete') {
                        unset($records[$write['db']][$id]);
                    } else {
                        $records[$write['db']][$id] = $write['values'][$n];
                    }
                }
            }
            $counter += $delta;
        }
        $seq++;
    }
}

/** A transaction journal's state, short: the records and the unknown ids by their hash, the pending transactions by seq */
function stateDigest(array $state): array
{
    foreach (['a', 'b'] as $db) {
        ksort($state['records'][$db]);
        ksort($state['unknown'][$db]);
    }
    return ['records' => md5(json_encode($state['records'])), 'unknown' => md5(json_encode($state['unknown'])), 'counter' => $state['counter'],
        'nextId' => $state['nextId'], 'nextSeq' => $state['nextSeq'], 'pending' => array_keys($state['pending'])];
}

/**
 * A transaction writer: transactions over its two databases (inserts of 1 to 8 records, now and then of hundreds;
 * updates; deletes; both counters raised by the same amount; one in ten taken back), journaled before and after,
 * with a line from inside the callback after its first write. Between them it reads its records and counters back.
 */
function txWriterMain(string $name, int $t, int $cap): void
{
    $work = getenv('SOAK_WORK');
    $journal = "$work/journal.$name.jsonl";
    $names = ['a' => TXA . $t, 'b' => TXB . $t];
    $db = engine(['shardSize' => 200]);
    $db->getDBs(false); // the store is open before the first session of its databases
    // That session recovers what a killed transaction left. The supervisor reads these two lines to tell whether a
    // kill fell inside it.
    appendLine($journal, ['t' => 'P', 'phase' => 'start', 'pid' => getmypid()]);
    $began = hrtime(true);
    foreach ($names as $dbName) {
        $db->find($dbName, ['id' => 0]);
    }
    appendLine($journal, ['t' => 'P', 'phase' => 'recovered', 'pid' => getmypid(), 'ms' => round((hrtime(true) - $began) / 1e6, 2)]);

    $state = replayTxJournal($journal);
    $records = $state['records'];
    $counter = $state['counter'];
    $open = !empty($state['pending']); // a transaction nobody has settled: the counters are not known
    $nextId = $state['nextId'];
    $seq = $state['nextSeq'];
    $ops = ['committed' => 0, 'aborted' => 0, 'failed' => 0, 'writes' => 0, 'read' => 0];
    $lastStats = 0.0;
    $value = function () {
        return bin2hex(random_bytes(mt_rand(4, 40)));
    };
    while (true) {
        if (is_file("$work/pause")) {
            paused($name);
            $state = replayTxJournal($journal); // what the verifier settled while this writer waited
            $records = $state['records'];
            $counter = $state['counter'];
            $open = !empty($state['pending']);
        }
        $writes = [];
        $touched = ['a' => [], 'b' => []];
        $large = mt_rand(1, 25) === 1; // a long transaction: a long undo when it is killed
        for ($i = mt_rand(1, 6); $i > 0; $i--) {
            $side = mt_rand(0, 1) ? 'a' : 'b';
            $free = array_values(array_diff(array_keys($records[$side]), $touched[$side]));
            $roll = mt_rand(1, 100);
            if ($free === [] || ($roll <= 45 && count($records[$side]) < $cap)) {
                $n = $large ? mt_rand(100, 400) : mt_rand(1, 8);
                $ids = range($nextId, $nextId + $n - 1);
                $nextId += $n;
                $writes[] = ['db' => $side, 'kind' => 'insert', 'ids' => $ids, 'values' => array_map($value, $ids)];
            } else {
                $id = $free[mt_rand(0, count($free) - 1)];
                $touched[$side][] = $id; // an id once in a transaction: the verifier can tell what was applied
                $writes[] = $roll <= 75 ? ['db' => $side, 'kind' => 'update', 'ids' => [$id], 'values' => [$value()]]
                    : ['db' => $side, 'kind' => 'delete', 'ids' => [$id], 'values' => [null]];
            }
        }
        $delta = mt_rand(1, 9);
        $abort = mt_rand(1, 10) === 1;
        appendLine($journal, ['t' => 'B', 'seq' => $seq, 'writes' => $writes, 'delta' => $delta, 'abort' => $abort]);
        try {
            $db->transaction(array_values($names), function ($tx) use ($names, $writes, $delta, $abort, $journal, $seq, $name) {
                foreach ($writes as $n => $write) {
                    $dbName = $names[$write['db']];
                    if ($write['kind'] === 'insert') {
                        $rows = [];
                        foreach ($write['ids'] as $i => $id) {
                            $rows[] = ['id' => $id, 'v' => $write['values'][$i]];
                        }
                        $result = $tx->insert($dbName, count($rows) === 1 ? $rows[0] : $rows);
                        $good = ($result['n'] ?? 0) === count($rows);
                    } elseif ($write['kind'] === 'update') {
                        $result = $tx->update($dbName, [['id' => $write['ids'][0]], ['set' => ['v' => $write['values'][0]]]]);
                        $good = ($result['n'] ?? 0) === 1;
                    } else {
                        $result = $tx->delete($dbName, ['id' => $write['ids'][0]]);
                        $good = ($result['n'] ?? 0) === 1;
                    }
                    if (!$good) {
                        workerError($name, "transaction $seq: {$write['kind']} in $dbName returned " . json_encode($result));
                    }
                    if ($n === 0) {
                        appendLine($journal, ['t' => 'I', 'seq' => $seq]); // a kill from here on fell inside the transaction
                    }
                }
                foreach ($names as $dbName) {
                    $tx->increment($dbName, ['id' => 0], 'v', $delta);
                }
                $seen = [$tx->find($names['a'], ['id' => 0])[0]['v'] ?? null, $tx->find($names['b'], ['id' => 0])[0]['v'] ?? null];
                if ($seen[0] !== $seen[1]) {
                    workerError($name, "transaction $seq: the counters differ inside it: " . json_encode($seen));
                }
                if ($abort) {
                    throw new SoakAbort();
                }
            });
            appendLine($journal, ['t' => 'A', 'seq' => $seq]);
            foreach ($writes as $write) {
                foreach ($write['ids'] as $i => $id) {
                    if ($write['kind'] === 'delete') {
                        unset($records[$write['db']][$id]);
                    } else {
                        $records[$write['db']][$id] = $write['values'][$i];
                    }
                }
            }
            $counter += $delta;
            $ops['committed']++;
            $ops['writes'] += count($writes);
        } catch (SoakAbort $e) {
            appendLine($journal, ['t' => 'F', 'seq' => $seq, 'code' => 0, 'message' => 'taken back']);
            $ops['aborted']++;
        } catch (\RuntimeException $e) {
            appendLine($journal, ['t' => 'F', 'seq' => $seq, 'code' => $e->getCode(), 'message' => $e->getMessage()]);
            $ops['failed']++;
            if ($e->getCode() === noneDB::OUTCOME_UNKNOWN) {
                $open = true;
                foreach ($writes as $write) {
                    foreach ($write['ids'] as $id) {
                        unset($records[$write['db']][$id]);
                    }
                }
            }
            if ($e->getCode() === noneDB::LOCK_FAILED) {
                $ops['lockTimeouts'] = ($ops['lockTimeouts'] ?? 0) + 1;
            } else {
                workerError($name, get_class($e) . ' ' . $e->getCode() . ': ' . $e->getMessage());
            }
        }
        $seq++;
        if (mt_rand(1, 5) === 1) {
            attempt($name, $ops, function () use ($db, $names, $records, $counter, $open, $name, &$ops) {
                $side = mt_rand(0, 1) ? 'a' : 'b';
                if ($records[$side] !== []) {
                    $id = array_rand($records[$side]);
                    $found = $db->find($names[$side], ['id' => $id]);
                    $ops['read']++;
                    if (count($found) !== 1 || $found[0]['v'] !== $records[$side][$id]) {
                        workerError($name, "read-your-writes: {$names[$side]} id $id is " . json_encode($found) . ', expected ' . json_encode($records[$side][$id]));
                    }
                }
                if (!$open) {
                    $seen = [$db->find($names['a'], ['id' => 0])[0]['v'] ?? null, $db->find($names['b'], ['id' => 0])[0]['v'] ?? null];
                    if ($seen !== [$counter, $counter]) {
                        workerError($name, 'the counters are ' . json_encode($seen) . ", expected $counter in both");
                    }
                }
            });
        }
        workerStats($name, $ops, $db, $lastStats, 1); // every second: it is killed long before ten
    }
}

/**
 * A transaction writer's two databases against its journal. A transaction a kill interrupted must be there with every
 * write of both databases or with none: one that is there in part is the error this is for. One that was to be taken
 * back is never there. The counter of each database is what the applied transactions add up to.
 * @return int[] [records, settled transactions]
 */
function verifyTx(noneDB $db, int $t, string $journal, array &$errors): array
{
    $names = ['a' => TXA . $t, 'b' => TXB . $t];
    $have = ['a' => [], 'b' => []];
    $counters = ['a' => null, 'b' => null];
    foreach ($names as $side => $name) {
        foreach ($db->find($name, 0) ?: [] as $record) { // the first session: what a kill left is recovered
            if ($record['id'] === 0) {
                $counters[$side] = $record['v'];
                continue;
            }
            if (isset($have[$side][$record['id']])) {
                $errors[] = "tx: writer $t $name id {$record['id']} twice";
            }
            $have[$side][$record['id']] = $record['v'];
        }
        $report = $db->checkIntegrity($name);
        if (!$report['ok']) {
            $errors[] = "checkIntegrity($name): " . json_encode(array_intersect_key($report, array_flip(['badLines', 'tornTail', 'indexMismatches', 'pendingRecovery', 'transaction'])));
        }
    }
    $settled = 0;
    foreach (replayTxJournal($journal)['pending'] as $seq => $op) {
        $applied = [];
        foreach ($op['writes'] as $write) {
            foreach ($write['ids'] as $n => $id) {
                $side = $have[$write['db']];
                $applied[] = $write['kind'] === 'delete' ? !array_key_exists($id, $side) : array_key_exists($id, $side) && $side[$id] === $write['values'][$n];
            }
        }
        $yes = count(array_filter($applied));
        if ($yes !== 0 && $yes !== count($applied)) {
            $errors[] = "tx: writer $t transaction $seq applied to $yes of " . count($applied) . ' writes';
        } elseif ($yes !== 0 && !empty($op['abort'])) {
            $errors[] = "tx: writer $t transaction $seq was to be taken back and is applied";
        }
        appendLine($journal, ['t' => 'R', 'seq' => $seq, 'applied' => $yes > 0]);
        $settled++;
    }
    $state = replayTxJournal($journal);
    foreach ($names as $side => $name) {
        foreach ($state['records'][$side] as $id => $value) {
            if (!array_key_exists($id, $have[$side])) {
                $errors[] = "tx: writer $t $name id $id lost (expected " . json_encode($value) . ')';
            } elseif ($have[$side][$id] !== $value) {
                $errors[] = "tx: writer $t $name id $id is " . json_encode($have[$side][$id]) . ', expected ' . json_encode($value);
            }
        }
        foreach (array_diff_key($have[$side], $state['records'][$side]) as $id => $value) {
            $errors[] = "tx: writer $t $name id $id exists, not written by it (" . json_encode($value) . ')';
        }
        if ($counters[$side] !== $state['counter']) {
            $errors[] = "tx: writer $t $name counter is " . json_encode($counters[$side]) . ", expected {$state['counter']}";
        }
    }
    return [count($have['a']) + count($have['b']), $settled];
}

/** Whether a transaction writer's journal ends inside a transaction: its last one wrote (I) and neither returned nor failed */
function txKilledInside(string $journal): bool
{
    $inside = false;
    foreach (tailLines($journal) as $line) {
        if ($line['t'] === 'I') {
            $inside = true;
        } elseif ($line['t'] === 'B' || $line['t'] === 'A' || $line['t'] === 'F') {
            $inside = false;
        }
    }
    return $inside;
}

/** How far the process $pid of a transaction writer came with its first session: null (not begun), "start", "recovered" */
function txPhase(string $journal, int $pid): ?string
{
    $phase = null;
    foreach (tailLines($journal, 65536) as $line) {
        if ($line['t'] === 'P' && $line['pid'] === $pid) {
            $phase = $line['phase'];
        }
    }
    return $phase;
}

/**
 * Whether a killed transaction left the database pending: "m" in the state record of its LOCK and an open header
 * behind it (docs/STORAGE_FORMAT.md §4.2.1). Read from the file, without the engine: nothing is recovered by looking.
 */
function lockPending(array $settings, string $name): bool
{
    $locator = substr(hash_hmac('sha256', 'nonedb4/db/' . $name, $settings['secret']), 0, 32);
    $raw = (string)@file_get_contents($settings['work'] . "/store/$locator.ndb4/LOCK", false, null, 0, 256);
    return in_array('m', array_slice(explode(' ', trim(substr($raw, 0, 128), " \0\n")), 1), true) && substr($raw, 128, 3) === 'T1 ';
}

// ---------------------------------------------------------------------------------------------- the verifier

/**
 * Check the store against the journals; settle every pending operation (R lines appended to its journal).
 * @return array ['ok' => bool, 'errors' => string[], 'settled' => int, 'records' => int, 'checked' => int]
 */
function verifyMain(int $big, bool $whole, array $writers, array $tx = []): array
{
    $work = getenv('SOAK_WORK');
    $errors = [];
    noneDB::clearStaticCache();
    $db = engine();
    foreach ([CRUD, BIG] as $name) {
        $report = $db->checkIntegrity($name);
        if (!$report['ok']) {
            $errors[] = "checkIntegrity($name): " . json_encode(array_intersect_key($report, array_flip(['badLines', 'tornTail', 'indexMismatches', 'pendingRecovery'])));
        }
    }
    // crud: the records of every writer, by id
    $actual = [];
    $all = $db->find(CRUD, 0);
    foreach ($all as $record) {
        $w = $record['w'];
        if (isset($actual[$w][$record['id']])) {
            $errors[] = "crud: writer $w id {$record['id']} twice";
        }
        $actual[$w][$record['id']] = $record['v'];
    }
    $settled = 0;
    foreach ($writers as $w => $journal) {
        $state = replayJournal($journal);
        $expected = $state['records'];
        $have = $actual[$w] ?? [];
        // pending operations: applied completely or not at all, decided by the store (nothing touched their ids since)
        foreach ($state['pending'] as $seq => $op) {
            $applied = [];
            foreach ($op['ids'] as $n => $id) {
                if ($op['op'] === 'delete') {
                    $applied[] = !array_key_exists($id, $have);
                } else {
                    $applied[] = array_key_exists($id, $have) && $have[$id] === $op['values'][$n];
                }
            }
            $yes = count(array_filter($applied));
            if ($yes !== 0 && $yes !== count($applied)) {
                $errors[] = "crud: writer $w operation $seq ({$op['op']}) applied to $yes of " . count($applied) . ' records';
            }
            appendLine($journal, ['t' => 'R', 'seq' => $seq, 'applied' => $yes > 0]);
            $settled++;
        }
        $expected = replayJournal($journal)['records'];
        foreach ($expected as $id => $value) {
            if (!array_key_exists($id, $have)) {
                $errors[] = "crud: writer $w id $id lost (expected " . json_encode($value) . ')';
            } elseif ($have[$id] !== $value) {
                $errors[] = "crud: writer $w id $id is " . json_encode($have[$id]) . ', expected ' . json_encode($value);
            }
        }
        foreach (array_diff_key($have, $expected) as $id => $value) {
            $errors[] = "crud: writer $w id $id exists, not written by it (" . json_encode($value) . ')';
        }
        unset($actual[$w]);
    }
    foreach (array_keys($actual) as $w) {
        $errors[] = "crud: records of an unknown writer $w";
    }
    // the transaction writers: each transaction in both of its databases, or in neither
    $txRecords = 0;
    foreach ($tx as $t => $journal) {
        [$records, $done] = verifyTx($db, $t, $journal, $errors);
        $txRecords += $records;
        $settled += $done;
    }
    // big: every record, or a sample
    $checked = 0;
    if (($count = $db->count(BIG)) !== $big) {
        $errors[] = "big: $count records, expected $big";
    }
    $chunks = $whole ? intdiv($big + 4999, 5000) : 4;
    for ($c = 0; $c < $chunks; $c++) {
        // the whole database 5000 keys at a time, or 4 × 5000 random keys
        $chunk = $whole ? range($c * 5000, min($big, ($c + 1) * 5000) - 1) : array_map(function () use ($big) {
            return mt_rand(0, $big - 1);
        }, range(1, 5000));
        $found = [];
        foreach ($db->find(BIG, ['key' => $chunk]) as $record) {
            $found[$record['key']] = $record;
        }
        foreach ($chunk as $i) {
            $checked++;
            if (!isset($found[$i]) || array_diff_key($found[$i], ['u' => 0, 'key' => 0]) !== array_diff_key(bigRecord($i), ['u' => 0])) {
                $errors[] = "big: key $i is " . json_encode($found[$i] ?? null);
                break 2;
            }
        }
        unset($found);
    }
    // a backup of crud restored into a store of its own holds the same records
    $backup = "$work/verify-backup";
    $scratch = "$work/verify-store";
    removeTree($backup);
    removeTree($scratch);
    try {
        $db->backup(CRUD, $backup);
        noneDB::clearStaticCache();
        $other = new noneDB(['secretKey' => getenv('SOAK_SECRET') . '-scratch', 'dbDir' => "$scratch/", 'cacheMemoryLimit' => (int)getenv('SOAK_CACHE')]);
        $other->restore($backup, CRUD);
        $restored = $other->find(CRUD, 0);
        $byKey = function (array $records) {
            $out = [];
            foreach ($records as $record) {
                $out[$record['key']] = $record;
            }
            ksort($out);
            return $out;
        };
        if ($byKey($restored) !== $byKey($all)) {
            $errors[] = 'backup and restore: ' . count($restored) . ' records, the store holds ' . count($all);
        }
        if (!$other->checkIntegrity(CRUD)['ok']) {
            $errors[] = 'backup and restore: the restored database fails checkIntegrity()';
        }
    } catch (\Throwable $e) {
        $errors[] = 'backup and restore: ' . get_class($e) . ': ' . $e->getMessage();
    }
    removeTree($backup);
    removeTree($scratch);
    foreach ($writers as $journal) {
        compactJournal($journal);
    }
    foreach ($tx as $journal) {
        compactTxJournal($journal);
    }
    return ['ok' => empty($errors), 'errors' => array_slice($errors, 0, 50), 'errorCount' => count($errors), 'settled' => $settled,
        'records' => count($all), 'txRecords' => $txRecords, 'checked' => $checked, 'whole' => $whole, 'peak' => memory_get_peak_usage()];
}

// ---------------------------------------------------------------------------------------------- the migration cycle

/**
 * A fixture written by an old release, migrated by noneDB-migrate.php killed at a random moment (always when $kill,
 * else two times in three; a run of these fixtures takes about 100 ms), run again until it finishes, compared with the
 * old release's own view, then restored byte for byte
 */
function migrationCycle(string $tool, string $fixture, bool $kill): array
{
    $work = getenv('SOAK_WORK');
    $base = "$work/migration";
    removeTree($base);
    $src = "$base/db/";
    $backup = "$base/backup/";
    copyTree(root() . "/tests/Migration/fixtures/$fixture/db", $src);
    $meta = json_decode((string)file_get_contents(root() . "/tests/Migration/fixtures/$fixture/fixture.json"), true);
    $before = snapshot($src);
    $target = 'soak-migration-target-' . bin2hex(random_bytes(8));
    $env = getenv();
    unset($env['NONEDB_DEV_MODE']);
    $env['NONEDB_SECRET'] = $target;
    $env['NONEDB_SOURCE_SECRET'] = $meta['sourceKey'];
    $run = function (array $args, ?int $killAfterMs) use ($tool, $env, $base) {
        $process = proc_open(array_merge([PHP_BINARY, $tool], $args, ['--json']), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $base, $env);
        if ($killAfterMs !== null) {
            usleep($killAfterMs * 1000);
            proc_terminate($process, 9);
        }
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        return [$status, json_decode((string)$out, true)];
    };
    $args = ["--dir=$src", "--backup-dir=$backup", '--confirm-stopped'];
    $killed = $kill || mt_rand(0, 2) > 0 ? mt_rand(0, 150) : null;
    $attempts = 0;
    [$status, $out] = $run($args, $killed);
    $interrupted = $status !== 0;
    $result = function (?string $error) use ($fixture, $killed, &$interrupted, &$attempts) {
        return ['ok' => $error === null, 'fixture' => $fixture, 'killedAfterMs' => $killed, 'interrupted' => $interrupted, 'reruns' => $attempts]
            + ($error === null ? [] : ['error' => $error]);
    };
    while ($status !== 0 && $attempts < 5) {
        $attempts++;
        [$status, $out] = $run($args, null);
    }
    // the run of the backup (a kill after it had finished leaves the next run nothing to do: it reports no run), with
    // its final verification recorded and its report written (MIGRATION.md §7.8)
    $runs = glob($backup . '*/journal.done.json') ?: [];
    $runId = count($runs) === 1 ? basename(dirname($runs[0])) : null;
    $done = $runId === null ? null : json_decode(trim((string)file_get_contents($runs[0])), true);
    if ($status !== 0 || $runId === null || !in_array($out['migrated']['run'] ?? null, [null, $runId], true)
        || ($done['state'] ?? null) !== 'FINAL_VERIFIED' || !is_file($backup . "$runId/report.json")) {
        return $result("the run did not finish (status $status, "
            . count($runs) . ' closed runs, state ' . ($done['state'] ?? 'none') . '): ' . json_encode($out));
    }
    $releases = array_keys($meta['oracles']);
    $release = end($releases);
    noneDB::clearStaticCache();
    $db = new noneDB(['secretKey' => $target, 'dbDir' => $src, 'autoCreateDB' => false]);
    foreach ($meta['oracles'][$release] as $name => $oracle) {
        $expected = [];
        foreach ($oracle['records'] as [$key, $record]) {
            $expected[$key] = $record;
        }
        $got = [];
        foreach ($db->find($name, 0) ?: [] as $record) {
            $got[$record['key']] = $record;
        }
        ksort($expected);
        ksort($got);
        if ($got !== $expected) {
            return $result("$name: " . count($got) . ' records, the old release returned ' . count($expected));
        }
    }
    unset($db);
    noneDB::clearStaticCache();
    [$status, $restored] = $run(["--dir=$src", "--backup-dir=$backup", '--restore=' . $runId], null);
    $after = snapshot($src);
    if ($status !== 0 || $after !== $before) {
        $differ = array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before));
        return $result("the restore exited with $status and left "
            . count($differ) . ' files different: ' . json_encode(array_slice($differ, 0, 10)) . ' ' . json_encode($restored));
    }
    removeTree($base);
    return $result(null);
}

// ---------------------------------------------------------------------------------------------- the supervisor

function childCommand(array $settings, string $role, array $roleArgs): array
{
    return [PHP_BINARY, '-d', 'memory_limit=' . $settings['memory'], __FILE__, 'child', $role, json_encode($roleArgs)];
}

/** Start a child process (no shell: a SIGKILL reaches PHP itself); its output goes to out.$name.log */
function spawn(array $settings, string $name, string $role, array $roleArgs)
{
    $env = getenv();
    $env['SOAK_WORK'] = $settings['work'];
    $env['SOAK_SECRET'] = $settings['secret'];
    $env['SOAK_CACHE'] = (string)$settings['cache'];
    $env['SOAK_LIB'] = $settings['lib'];
    @unlink($settings['work'] . "/paused.$name"); // a killed worker's mark is not the new one's
    $log = fopen($settings['work'] . "/out.$name.log", 'ab');
    $process = proc_open(childCommand($settings, $role, $roleArgs + ['name' => $name]), [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes, null, $env);
    fclose($log);
    return $process;
}

/** Run a child to its end; its result is the file it wrote (none: it failed) */
function runChildSync(array $settings, string $role, array $roleArgs): array
{
    $file = $settings['work'] . "/result.$role.json";
    @unlink($file);
    $status = proc_close(spawn($settings, $role, $role, $roleArgs));
    $result = json_decode((string)@file_get_contents($file), true);
    return is_array($result) ? $result : ['ok' => false, 'errors' => ["$role exited with $status and no result (out.$role.log)"], 'errorCount' => 1];
}

/** Pause the workers: each finishes its operation and waits (paused.$name) */
function pauseWorkers(array $settings, array $workers): bool
{
    foreach (array_keys($workers) as $name) {
        @unlink($settings['work'] . "/paused.$name");
    }
    touch($settings['work'] . '/pause');
    $deadline = microtime(true) + 180;
    while (microtime(true) < $deadline) {
        $waiting = 0;
        foreach (array_keys($workers) as $name) {
            if (!is_file($settings['work'] . "/paused.$name")) {
                $waiting++;
            }
        }
        if ($waiting === 0) {
            return true;
        }
        usleep(100000);
    }
    return false;
}


function supervise(array $settings, array $options): int
{
    $work = $settings['work'];
    $out = $settings['out'];
    $hours = (float)($options['hours'] ?? 24);
    $writers = (int)($options['writers'] ?? 4);
    $readers = (int)($options['readers'] ?? 2);
    $big = (int)($options['big'] ?? 2000000);
    $cap = (int)($options['cap'] ?? 2500);
    $verifyMinutes = (float)($options['verify-minutes'] ?? 10);
    [$killMin, $killMax] = array_map('intval', explode(',', (string)($options['kill-seconds'] ?? '10,90')));
    $tool = (string)($options['tool'] ?? root() . '/noneDB-migrate.php');
    $txWriters = (int)($options['tx-writers'] ?? 2);
    $txCap = (int)($options['tx-cap'] ?? 1500);
    [$txKillMin, $txKillMax] = array_map('intval', explode(',', (string)($options['tx-kill-ms'] ?? '200,800')));
    $chase = (float)($options['tx-chase'] ?? 0.5);
    $started = time();
    $deadline = $started + (int)($hours * 3600);
    $events = "$out/events.jsonl";
    appendLine($events, ['t' => $started, 'event' => 'start', 'hours' => $hours, 'writers' => $writers, 'cap' => $cap, 'readers' => $readers, 'big' => $big,
        'memory' => $settings['memory'], 'cache' => $settings['cache'], 'lib' => $settings['lib'], 'sha256' => hash_file('sha256', $settings['lib'])]);

    $setup = runChildSync($settings, 'setup', ['big' => $big]);
    if (empty($setup['ok'])) {
        fail('setup failed: ' . json_encode($setup));
    }
    appendLine($events, ['t' => time(), 'event' => 'setup', 'seconds' => $setup['seconds']]);
    if ($txWriters > 0 && empty($setup['transactions'])) {
        $txWriters = 0; // a library from before transaction()
    } elseif ($txWriters > 0) {
        $txSetup = runChildSync($settings, 'txsetup', ['writers' => $txWriters]);
        if (empty($txSetup['ok'])) {
            fail('the set-up of the transaction writers failed: ' . json_encode($txSetup));
        }
    }
    appendLine($events, ['t' => time(), 'event' => 'transactions', 'writers' => $txWriters, 'library' => !empty($setup['transactions'])]);

    $roles = [];
    for ($w = 1; $w <= $writers; $w++) {
        $roles["writer$w"] = ['writer', ['w' => $w, 'cap' => $cap]];
    }
    for ($r = 1; $r <= $readers; $r++) {
        $roles["reader$r"] = ['reader', ['big' => $big]];
    }
    $roles['bigwriter'] = ['bigwriter', ['big' => $big]];
    $txJournals = [];
    for ($t = 1; $t <= $txWriters; $t++) {
        $roles["txwriter$t"] = ['txwriter', ['t' => $t, 'cap' => $txCap]];
        $txJournals[$t] = "$work/journal.txwriter$t.jsonl";
    }
    $journals = [];
    for ($w = 1; $w <= $writers; $w++) {
        $journals[$w] = "$work/journal.writer$w.jsonl";
    }
    $processes = [];
    foreach ($roles as $name => [$role, $roleArgs]) {
        $processes[$name] = spawn($settings, $name, $role, $roleArgs);
    }

    $kills = 0;
    $verifications = 0;
    $failedChecks = 0;
    $migrations = 0;
    $nextKill = time() + mt_rand($killMin, $killMax);
    $nextTxKill = microtime(true) + mt_rand($txKillMin, $txKillMax) / 1000;
    $chaseDelay = 80.0; // ms from the start of a process to the kill aimed at its recovery; follows what the kills hit
    // What a kill of a transaction writer found: inside a transaction (its journal), a database left pending (LOCK)
    $txKilled = function (string $name) use ($settings, $txJournals): array {
        $t = (int)substr($name, 8);
        return ['inside' => txKilledInside($txJournals[$t]), 'pending' => lockPending($settings, TXA . $t) || lockPending($settings, TXB . $t)];
    };
    $nextVerify = time() + (int)($verifyMinutes * 60);
    $final = false;
    while (true) {
        $now = time();
        foreach ($processes as $name => $process) {
            if (!proc_get_status($process)['running']) {
                // a worker never stops by itself: one that did crashed
                proc_close($process);
                appendLine($events, ['t' => $now, 'event' => 'exited', 'who' => $name]);
                workerErrorFile($work, $name, 'exited by itself (see out.' . $name . '.log)');
                $processes[$name] = spawn($settings, $name, $roles[$name][0], $roles[$name][1]);
            }
        }
        if ($now >= $deadline) {
            $final = true;
        }
        if ($final || $now >= $nextVerify) {
            if (!pauseWorkers($settings, $processes)) {
                appendLine($events, ['t' => time(), 'event' => 'pause-timeout']);
                workerErrorFile($work, 'supervisor', 'the workers did not pause within 180 s');
            }
            $verifications++;
            $result = runChildSync($settings, 'verify', ['big' => $big, 'whole' => $final || $verifications % 6 === 0, 'writers' => $journals, 'tx' => $txJournals]);
            if (empty($result['ok'])) {
                $failedChecks++;
            }
            appendLine($events, ['t' => time(), 'event' => 'verify', 'n' => $verifications] + $result);
            if ($verifications % 3 === 0 || $final) {
                $migrations++;
                $fixture = FIXTURES[mt_rand(0, count(FIXTURES) - 1)];
                $migration = runChildSync($settings, 'migration', ['tool' => $tool, 'fixture' => $fixture]);
                if (empty($migration['ok'])) {
                    $failedChecks++;
                }
                appendLine($events, ['t' => time(), 'event' => 'migration', 'n' => $migrations] + $migration);
            }
            appendLine($events, ['t' => time(), 'event' => 'disk', 'bytes' => (int)trim((string)shell_exec('du -sk ' . escapeshellarg("$work/store") . ' | cut -f1')) * 1024]);
            if ($final) {
                break;
            }
            @unlink("$work/pause");
            $nextVerify = time() + (int)($verifyMinutes * 60);
        }
        if (time() >= $nextKill) {
            $names = array_keys($processes);
            $name = $names[mt_rand(0, count($names) - 1)];
            proc_terminate($processes[$name], 9);
            proc_close($processes[$name]);
            $kills++;
            appendLine($events, ['t' => time(), 'event' => 'kill', 'who' => $name] + (strncmp($name, 'txwriter', 8) === 0 ? $txKilled($name) : []));
            // the journal of a killed writer may end in an operation it never finished: the next verification settles it
            $processes[$name] = spawn($settings, $name, $roles[$name][0], $roles[$name][1]);
            $nextKill = time() + mt_rand($killMin, $killMax);
        }
        if ($txWriters > 0 && microtime(true) >= $nextTxKill) {
            $name = 'txwriter' . mt_rand(1, $txWriters);
            proc_terminate($processes[$name], 9);
            proc_close($processes[$name]);
            $event = ['t' => time(), 'event' => 'txkill', 'who' => $name] + $txKilled($name);
            $processes[$name] = spawn($settings, $name, 'txwriter', $roles[$name][1]);
            if ($event['pending'] && mt_rand(0, 999) < $chase * 1000) {
                // A second kill, aimed at the recovery the new process runs in its first session. Nobody else opens
                // these databases, so they are pending until then.
                $pid = proc_get_status($processes[$name])['pid'];
                $delay = $chaseDelay * (0.5 + mt_rand(0, 1000) / 1000);
                usleep((int)($delay * 1000));
                proc_terminate($processes[$name], 9);
                proc_close($processes[$name]);
                $phase = txPhase($txJournals[(int)substr($name, 8)], $pid);
                // inside the recovery: its first session had begun and a database is still pending
                $event['chase'] = $phase === 'start' && $txKilled($name)['pending'] ? 'recovery' : ($phase === null ? 'early' : 'late');
                $event['chaseMs'] = round($delay, 1);
                $chaseDelay = max(5.0, min(2000.0, $chaseDelay * ($event['chase'] === 'early' ? 1.1 : ($event['chase'] === 'late' ? 0.92 : 1.0))));
                $processes[$name] = spawn($settings, $name, 'txwriter', $roles[$name][1]);
            }
            appendLine($events, $event);
            $nextTxKill = microtime(true) + mt_rand($txKillMin, $txKillMax) / 1000;
        }
        usleep($txWriters > 0 ? 50000 : 200000);
    }
    foreach ($processes as $process) {
        proc_terminate($process, 9);
        proc_close($process);
    }
    @unlink("$work/pause");
    return report($settings, $started);
}

function workerErrorFile(string $work, string $who, string $message): void
{
    appendLine("$work/errors.jsonl", ['t' => time(), 'who' => $who, 'error' => $message]);
}

function report(array $settings, int $started): int
{
    $work = $settings['work'];
    $out = $settings['out'];
    $events = readLines("$out/events.jsonl");
    $errors = readLines("$work/errors.jsonl");
    $start = $events[0];
    $verifies = array_values(array_filter($events, function ($e) {
        return $e['event'] === 'verify';
    }));
    $migrations = array_values(array_filter($events, function ($e) {
        return $e['event'] === 'migration';
    }));
    $kills = array_count_values(array_column(array_filter($events, function ($e) {
        return $e['event'] === 'kill';
    }), 'who'));
    $disk = array_values(array_filter($events, function ($e) {
        return $e['event'] === 'disk';
    }));
    // The kills of transaction writers by what they hit (the aims of plan §8.6: 1000 inside a transaction, 100 inside a recovery)
    $txEvents = array_values(array_filter($events, function ($e) {
        return $e['event'] === 'txkill' || ($e['event'] === 'kill' && isset($e['inside']));
    }));
    $txStart = array_values(array_filter($events, function ($e) {
        return $e['event'] === 'transactions';
    }))[0] ?? ['writers' => 0, 'library' => false];
    $count = function (string $member, $value) use ($txEvents): int {
        return count(array_filter($txEvents, function ($e) use ($member, $value) {
            return ($e[$member] ?? null) === $value;
        }));
    };
    $tx = ['writers' => $txStart['writers'], 'library' => $txStart['library'], 'kills' => count($txEvents), 'insideTransaction' => $count('inside', true),
        'leftPending' => $count('pending', true), 'secondKills' => count(array_filter($txEvents, function ($e) {
            return isset($e['chase']);
        })), 'insideRecovery' => $count('chase', 'recovery'), 'tooEarly' => $count('chase', 'early'), 'tooLate' => $count('chase', 'late')];
    $tx['aims'] = ['insideTransaction' => [1000, $tx['insideTransaction'] >= 1000], 'insideRecovery' => [100, $tx['insideRecovery'] >= 100]];
    $stats = [];
    foreach (glob("$work/stats.*.jsonl") as $file) {
        $name = substr(basename($file, '.jsonl'), 6);
        $lines = readLines($file);
        $last = [];
        foreach ($lines as $line) {
            $last[$line['pid']] = $line['ops']; // the last report of each process
        }
        $ops = [];
        foreach ($last as $counters) {
            foreach ($counters as $op => $count) {
                $ops[$op] = ($ops[$op] ?? 0) + $count;
            }
        }
        $stats[$name] = ['processes' => count($last), 'peak' => max(array_column($lines, 'peak') ?: [0]), 'ops' => $ops];
    }
    ksort($stats);
    $failedVerifies = count(array_filter($verifies, function ($v) {
        return empty($v['ok']);
    }));
    $failedMigrations = count(array_filter($migrations, function ($m) {
        return empty($m['ok']);
    }));
    $ok = $failedVerifies === 0 && $failedMigrations === 0 && empty($errors) && !empty($verifies);
    $summary = ['ok' => $ok, 'started' => date('c', $started), 'ended' => date('c'), 'hours' => round((time() - $started) / 3600, 2),
        'library' => $start['lib'], 'sha256' => $start['sha256'], 'php' => PHP_VERSION, 'os' => php_uname('s') . ' ' . php_uname('r'),
        'writers' => $start['writers'], 'readers' => $start['readers'], 'big' => $start['big'], 'memory' => $start['memory'], 'cache' => $start['cache'],
        'kills' => $kills, 'verifications' => count($verifies), 'failedVerifications' => $failedVerifies, 'settled' => array_sum(array_column($verifies, 'settled')),
        'migrations' => count($migrations), 'failedMigrations' => $failedMigrations,
        'migrationsInterrupted' => count(array_filter($migrations, function ($m) {
            return !empty($m['interrupted']);
        })),
        'migrationFixtures' => array_count_values(array_column($migrations, 'fixture')),
        'errors' => count($errors), 'firstErrors' => array_slice($errors, 0, 20), 'workers' => $stats,
        'diskFirst' => $disk[0]['bytes'] ?? null, 'diskLast' => end($disk)['bytes'] ?? null,
        'crudRecordsLast' => end($verifies)['records'] ?? null, 'transactions' => $tx];
    file_put_contents("$out/soak.json", json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $md = "# noneDB soak test\n\n"
        . '- **Result:** ' . ($ok ? 'OK' : '**FAILED**') . "\n"
        . "- **Run:** {$summary['started']} → {$summary['ended']} ({$summary['hours']} h), PHP {$summary['php']}, {$summary['os']}\n"
        . "- **Library:** `{$summary['library']}` (sha256 `" . substr((string)$summary['sha256'], 0, 12) . "…`)\n"
        . "- **Processes:** {$summary['writers']} writers on \"crud\", {$summary['readers']} readers and 1 writer on \"big\" ({$summary['big']} records); "
        . "`memory_limit` {$summary['memory']}, `cacheMemoryLimit` {$summary['cache']} bytes\n"
        . '- **Kills (SIGKILL) and restarts:** ' . array_sum($kills) . ' (' . implode(', ', array_map(function ($k, $v) {
            return "$k $v";
        }, array_keys($kills), $kills)) . ")\n"
        . "- **Verifications:** {$summary['verifications']} by a separate process, {$summary['failedVerifications']} failed; "
        . "{$summary['settled']} interrupted operations settled (applied or not, never in part)\n"
        . "- **Migrations** killed at a random moment, run again, compared with the old release, restored: {$summary['migrations']} "
        . "({$summary['migrationsInterrupted']} interrupted by the kill), {$summary['failedMigrations']} failed\n"
        . '- **Transaction writers:** ' . ($tx['writers'] === 0 ? 'none' . ($tx['library'] ? '' : ' (the library has no transaction())')
            : "{$tx['writers']}, each on two databases of its own. Kills of them: {$tx['kills']}; inside a transaction (after its first write, before it "
            . "returned): **{$tx['insideTransaction']}** (aim 1000: " . ($tx['aims']['insideTransaction'][1] ? 'reached' : 'not reached') . "); a database left pending: {$tx['leftPending']}. "
            . "Second kills aimed at the recovery: {$tx['secondKills']}; inside it: **{$tx['insideRecovery']}** (aim 100: " . ($tx['aims']['insideRecovery'][1] ? 'reached' : 'not reached')
            . "), too early {$tx['tooEarly']}, too late {$tx['tooLate']}") . "\n"
        . "- **Errors reported by the workers:** {$summary['errors']}\n"
        . '- **Disk of the store:** first verification ' . round(($summary['diskFirst'] ?? 0) / 1048576, 1) . ' MiB, last ' . round(($summary['diskLast'] ?? 0) / 1048576, 1) . " MiB\n\n"
        . "| Process | Started | Peak memory | Operations (all its processes, as last reported: every 10 s, a transaction writer every second) |\n|---|---|---|---|\n";
    foreach ($stats as $name => $s) {
        $md .= "| $name | {$s['processes']} | " . round($s['peak'] / 1048576, 1) . ' MiB | ' . json_encode($s['ops']) . " |\n";
    }
    if (!empty($errors)) {
        $md .= "\n## First errors\n\n";
        foreach (array_slice($errors, 0, 20) as $e) {
            $md .= "- {$e['who']}: {$e['error']}\n";
        }
    }
    file_put_contents("$out/soak.md", $md);
    echo $md;
    return $ok ? 0 : 1;
}

// ---------------------------------------------------------------------------------------------- the self-check

/**
 * The verifier finds what it must. A writer works a few seconds, then, behind its back:
 * - lost: a record of it deleted; changed: one changed; phantom: one it never wrote;
 * - partial: an insert of two records the journal began, one of them in the store (applied in part);
 * - interrupted: an insert the journal began and never ended, in the store completely: settled as applied, no error.
 * Each case must give its own error (or none); then every fixture goes through the migration cycle.
 */
function selfCheck(array $settings): int
{
    $work = $settings['work'];
    $journal = "$work/journal.writer1.jsonl";
    $setup = runChildSync($settings, 'setup', ['big' => 5000]);
    if (empty($setup['ok'])) {
        fail('setup failed');
    }
    $writer = spawn($settings, 'writer1', 'writer', ['w' => 1, 'cap' => 2500]);
    sleep(5);
    pauseWorkers($settings, ['writer1' => true]);
    proc_terminate($writer, 9);
    proc_close($writer);
    @unlink("$work/pause");
    putenv("SOAK_WORK=$work");
    putenv('SOAK_SECRET=' . $settings['secret']);
    putenv('SOAK_CACHE=' . $settings['cache']);
    $verify = function () use ($settings, $journal) {
        noneDB::clearStaticCache();
        return runChildSync($settings, 'verify', ['big' => 5000, 'whole' => false, 'writers' => [1 => $journal]]);
    };
    $db = function () {
        noneDB::clearStaticCache();
        return engine();
    };
    $begin = function (array $op) use ($journal) {
        $seq = replayJournal($journal)['nextSeq'];
        appendLine($journal, ['t' => 'B', 'seq' => $seq] + $op);
        return $seq;
    };
    $results = [];
    $clean = $verify();
    $results['clean'] = ['pass' => !empty($clean['ok']) && $clean['records'] > 0, 'records' => $clean['records'], 'errors' => $clean['errors']];
    $victim = $db()->find(CRUD, ['w' => 1])[0];
    $cases = [
        'lost' => [function () use ($db, $victim) {
            $db()->delete(CRUD, ['key' => $victim['key']]);
        },
            ["crud: writer 1 id {$victim['id']} lost (expected " . json_encode($victim['v']) . ')'],
            function () use ($db, $victim) {
                $db()->insert(CRUD, ['w' => 1, 'id' => $victim['id'], 'v' => $victim['v']]);
            }],
        'changed' => [function () use ($db, $victim) {
            $db()->update(CRUD, [['w' => 1, 'id' => $victim['id']], ['set' => ['v' => 'changed']]]);
        },
            ["crud: writer 1 id {$victim['id']} is \"changed\", expected " . json_encode($victim['v'])],
            function () use ($db, $victim) {
                $db()->update(CRUD, [['w' => 1, 'id' => $victim['id']], ['set' => ['v' => $victim['v']]]]);
            }],
        'phantom' => [function () use ($db) {
            $db()->insert(CRUD, ['w' => 1, 'id' => 900000, 'v' => 'phantom']);
        },
            ['crud: writer 1 id 900000 exists, not written by it ("phantom")'],
            function () use ($db) {
                $db()->delete(CRUD, ['w' => 1, 'id' => 900000]);
            }],
        'partial' => [function () use ($db, $begin, &$partialSeq) {
            $partialSeq = $begin(['op' => 'insert', 'ids' => [900001, 900002], 'values' => ['p1', 'p2']]);
            $db()->insert(CRUD, ['w' => 1, 'id' => 900001, 'v' => 'p1']);
        },
            // settled as applied (it was, in part): the record it did not write is then missing too
            ['crud: writer 1 operation %d (insert) applied to 1 of 2 records', 'crud: writer 1 id 900002 lost (expected "p2")'],
            // the verifier settled it as applied: the store gets the record it lacks
            function () use ($db) {
                $db()->insert(CRUD, ['w' => 1, 'id' => 900002, 'v' => 'p2']);
            }],
        'interrupted' => [function () use ($db, $begin) {
            $begin(['op' => 'insert', 'ids' => [900003, 900004], 'values' => ['i3', 'i4']]);
            $db()->insert(CRUD, [['w' => 1, 'id' => 900003, 'v' => 'i3'], ['w' => 1, 'id' => 900004, 'v' => 'i4']]);
        }, null, null],
    ];
    $partialSeq = null;
    foreach ($cases as $case => [$break, $expected, $repair]) {
        $break();
        $found = $verify();
        if ($expected === null) {
            $model = replayJournal($journal)['records'];
            $pass = !empty($found['ok']) && $found['settled'] === 1 && ($model[900003] ?? null) === 'i3' && ($model[900004] ?? null) === 'i4';
        } else {
            $expected = array_map(function ($error) use ($partialSeq) {
                return sprintf($error, (int)$partialSeq);
            }, $expected);
            $pass = empty($found['ok']) && $found['errors'] === $expected && $found['errorCount'] === count($expected);
        }
        $results[$case] = ['pass' => $pass, 'expected' => $expected, 'errors' => $found['errors'], 'settled' => $found['settled']];
        if ($repair !== null) {
            $repair();
            $after = $verify();
            $results[$case]['repaired'] = !empty($after['ok']);
            $results[$case]['pass'] = $results[$case]['pass'] && $results[$case]['repaired'];
        }
    }
    // a writer started again after a kill picks its records from the replay: an unfinished operation's id is not among
    // them, whether the operation reached the store or not, until the verifier has settled it
    [$applied, $notApplied] = array_slice(array_keys(replayJournal($journal)['records']), 0, 2);
    $old = replayJournal($journal)['records'][$notApplied];
    $begin(['op' => 'delete', 'ids' => [$applied], 'values' => [null]]);
    $db()->delete(CRUD, ['w' => 1, 'id' => $applied]);
    $begin(['op' => 'update', 'ids' => [$notApplied], 'values' => ['never written']]);
    $pending = replayJournal($journal);
    $found = $verify();
    $model = replayJournal($journal)['records'];
    $results['unfinished'] = ['pass' => !array_key_exists($applied, $pending['records']) && !array_key_exists($notApplied, $pending['records'])
        && isset($pending['unknown'][$applied], $pending['unknown'][$notApplied]) && !empty($found['ok']) && $found['settled'] === 2
        && !array_key_exists($applied, $model) && ($model[$notApplied] ?? null) === $old, 'errors' => $found['errors'], 'settled' => $found['settled']];
    // Transactions: the verifier counts one over two databases all or nothing. The states are made with plain writes
    // behind the journal's back (no transaction() is needed for that): a transaction that is there in one database only
    // must give its error.
    $txJournal = "$work/journal.txwriter1.jsonl";
    $txSetup = runChildSync($settings, 'txsetup', ['writers' => 1]);
    $verifyTx = function () use ($settings, $journal, $txJournal) {
        noneDB::clearStaticCache();
        return runChildSync($settings, 'verify', ['big' => 5000, 'whole' => false, 'writers' => [1 => $journal], 'tx' => [1 => $txJournal]]);
    };
    $txBegin = function (array $writes, int $delta, bool $abort = false) use ($txJournal) {
        $seq = replayTxJournal($txJournal)['nextSeq'];
        appendLine($txJournal, ['t' => 'B', 'seq' => $seq, 'writes' => $writes, 'delta' => $delta, 'abort' => $abort]);
        return $seq;
    };
    // what a transaction would have written, in the databases of $sides only
    $txApply = function (array $writes, array $sides, int $delta) use ($db) {
        foreach ($writes as $write) {
            if (!in_array($write['db'], $sides, true)) {
                continue;
            }
            $name = ($write['db'] === 'a' ? TXA : TXB) . '1';
            foreach ($write['ids'] as $n => $id) {
                if ($write['kind'] === 'insert') {
                    $db()->insert($name, ['id' => $id, 'v' => $write['values'][$n]]);
                } elseif ($write['kind'] === 'update') {
                    $db()->update($name, [['id' => $id], ['set' => ['v' => $write['values'][$n]]]]);
                } else {
                    $db()->delete($name, ['id' => $id]);
                }
            }
        }
        foreach ($sides as $side) {
            $db()->increment(($side === 'a' ? TXA : TXB) . '1', ['id' => 0], 'v', $delta);
        }
    };
    $insert = function (string $side, array $ids, array $values) {
        return ['db' => $side, 'kind' => 'insert', 'ids' => $ids, 'values' => $values];
    };
    $txCase = function (string $case, ?array $expected, array $found, ?array $model = null) use (&$results, $txJournal) {
        $state = replayTxJournal($txJournal);
        $pass = $expected === null ? !empty($found['ok']) : empty($found['ok']) && $found['errors'] === $expected && $found['errorCount'] === count($expected);
        if ($model !== null) {
            $pass = $pass && [$state['records']['a'], $state['records']['b'], $state['counter']] === $model;
        }
        $results[$case] = ['pass' => $pass, 'expected' => $expected, 'errors' => $found['errors'], 'settled' => $found['settled'] ?? null];
    };
    if (empty($txSetup['ok'])) {
        $results['transactions: set-up'] = ['pass' => false, 'errors' => $txSetup['errors'] ?? []];
    } else {
        // committed: both databases
        $writes = [$insert('a', [1, 2], ['a1', 'a2']), $insert('b', [3], ['b3'])];
        $seq = $txBegin($writes, 5);
        $txApply($writes, ['a', 'b'], 5);
        appendLine($txJournal, ['t' => 'A', 'seq' => $seq]);
        $txCase('transaction: committed', null, $verifyTx(), [[1 => 'a1', 2 => 'a2'], [3 => 'b3'], 5]);
        // half: the journal began it, one database has it
        $writes = [['db' => 'a', 'kind' => 'update', 'ids' => [1], 'values' => ['a1x']], $insert('a', [4], ['a4']), $insert('b', [5], ['b5']),
            ['db' => 'b', 'kind' => 'delete', 'ids' => [3], 'values' => [null]]];
        $seq = $txBegin($writes, 2);
        $txApply($writes, ['a'], 2);
        $txCase('transaction: in one database only', ["tx: writer 1 transaction $seq applied to 2 of 4 writes", 'tx: writer 1 txb1 id 5 lost (expected "b5")',
            'tx: writer 1 txb1 id 3 exists, not written by it ("b3")', 'tx: writer 1 txb1 counter is 5, expected 7'], $verifyTx());
        $txApply($writes, ['b'], 2); // settled as applied (it was, in part): the other database gets what it lacks
        $txCase('transaction: in one database only, repaired', null, $verifyTx(), [[1 => 'a1x', 2 => 'a2', 4 => 'a4'], [5 => 'b5'], 7]);
        // interrupted after its commit: everything is there, the journal has no end
        $writes = [['db' => 'a', 'kind' => 'delete', 'ids' => [2], 'values' => [null]], ['db' => 'b', 'kind' => 'update', 'ids' => [5], 'values' => ['b5x']]];
        $txBegin($writes, 1);
        $txApply($writes, ['a', 'b'], 1);
        $found = $verifyTx();
        $txCase('transaction: interrupted, all of it there', null, $found, [[1 => 'a1x', 4 => 'a4'], [5 => 'b5x'], 8]);
        $results['transaction: interrupted, all of it there']['pass'] = $results['transaction: interrupted, all of it there']['pass'] && $found['settled'] === 1;
        // interrupted before anything was written
        $txBegin([$insert('a', [6], ['a6']), $insert('b', [7], ['b7'])], 3);
        $found = $verifyTx();
        $txCase('transaction: interrupted, nothing of it there', null, $found, [[1 => 'a1x', 4 => 'a4'], [5 => 'b5x'], 8]);
        $results['transaction: interrupted, nothing of it there']['pass'] = $results['transaction: interrupted, nothing of it there']['pass'] && $found['settled'] === 1;
        // one that was to be taken back, and is there
        $writes = [$insert('a', [8], ['a8']), $insert('b', [9], ['b9'])];
        $seq = $txBegin($writes, 4, true);
        $txApply($writes, ['a', 'b'], 4);
        $txCase('transaction: taken back, and there', ["tx: writer 1 transaction $seq was to be taken back and is applied"], $verifyTx());
        // the counters: one database's raised behind the journal's back
        $db()->increment(TXB . '1', ['id' => 0], 'v', 1);
        $txCase('transaction: the counters differ', ['tx: writer 1 txb1 counter is 13, expected 12'], $verifyTx());
        $db()->increment(TXB . '1', ['id' => 0], 'v', -1);
        $txCase('transaction: the counters differ, repaired', null, $verifyTx(), [[1 => 'a1x', 4 => 'a4', 8 => 'a8'], [5 => 'b5x', 9 => 'b9'], 12]);
        // the writer itself, where the library has transaction(): some seconds of work, then kills at random moments
        if (method_exists('noneDB', 'transaction')) {
            $writer = spawn($settings, 'txwriter1', 'txwriter', ['t' => 1, 'cap' => 1500]);
            sleep(4);
            pauseWorkers($settings, ['txwriter1' => true]);
            proc_terminate($writer, 9);
            proc_close($writer);
            @unlink("$work/pause");
            $found = $verifyTx();
            $results['transaction writer: some seconds of work'] = ['pass' => !empty($found['ok']) && $found['txRecords'] > 5, 'records' => $found['txRecords'], 'errors' => $found['errors']];
            $inside = 0;
            $pending = 0;
            for ($i = 0; $i < 20; $i++) {
                $writer = spawn($settings, 'txwriter1', 'txwriter', ['t' => 1, 'cap' => 1500]);
                usleep(mt_rand(250000, 700000));
                proc_terminate($writer, 9);
                proc_close($writer);
                $inside += txKilledInside($txJournal) ? 1 : 0;
                $pending += lockPending($settings, TXA . '1') || lockPending($settings, TXB . '1') ? 1 : 0;
            }
            $found = $verifyTx();
            $results['transaction writer: killed twenty times'] = ['pass' => !empty($found['ok']) && $inside > 0 && $pending > 0, 'insideTransaction' => $inside,
                'leftPending' => $pending, 'settled' => $found['settled'], 'errors' => $found['errors']];
        } else {
            $results['transaction writer (not run: the library has no transaction())'] = ['pass' => true];
        }
    }
    // a long journal, replayed in a process of the run's memory limit: a fast machine writes some megabytes a minute to
    // a transaction writer's journal, which is compacted only at a verification (every --verify-minutes)
    $long = "$work/journal.long.jsonl";
    $model = longTxJournal($long, 32 * 1024 * 1024);
    $replayed = runChildSync($settings, 'replay', ['file' => $long]);
    $results['a journal of 32 MiB is replayed within the memory limit'] = ['pass' => !empty($replayed['ok']) && $replayed['state'] === $model,
        'bytes' => filesize($long), 'peak' => $replayed['peak'] ?? null, 'errors' => $replayed['errors'] ?? []];
    @unlink($long);
    foreach (FIXTURES as $fixture) {
        $migration = runChildSync($settings, 'migration', ['tool' => root() . '/noneDB-migrate.php', 'fixture' => $fixture, 'kill' => true]);
        $results["migration $fixture"] = ['pass' => !empty($migration['ok'])] + $migration;
    }
    file_put_contents($settings['out'] . '/self-check.json', json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $failed = 0;
    foreach ($results as $case => $result) {
        echo ($result['pass'] ? 'ok    ' : 'FAILED'), " $case", isset($result['killedAfterMs']) ? " (killed after {$result['killedAfterMs']} ms: " . (!empty($result['interrupted']) ? 'interrupted' : 'already done') . ", {$result['reruns']} reruns)" : '', "\n";
        $failed += $result['pass'] ? 0 : 1;
    }
    return $failed === 0 ? 0 : 1;
}

// ---------------------------------------------------------------------------------------------- main

if ($mode === 'child') {
    [$role, $json] = [$args[0], $args[1]];
    $roleArgs = json_decode($json, true);
    require getenv('SOAK_LIB');
    mt_srand(random_int(0, PHP_INT_MAX));
    $work = getenv('SOAK_WORK');
    switch ($role) {
        case 'setup':
            $t = microtime(true);
            $db = engine(['shardSize' => 100000]);
            $big = $roleArgs['big'];
            if ($db->count(BIG) === 0) {
                for ($from = 0; $from < $big; $from += 20000) {
                    $db->insert(BIG, array_map('bigRecord', range($from, min($big, $from + 20000) - 1)));
                }
                $db->createFieldIndex(BIG, 'g');
            }
            noneDB::clearStaticCache();
            $crud = engine(['shardSize' => 1000]);
            $crud->createFieldIndex(CRUD, 'w');
            file_put_contents("$work/result.setup.json", json_encode(['ok' => true, 'seconds' => round(microtime(true) - $t, 1),
                'transactions' => method_exists('noneDB', 'transaction')]));
            break;
        case 'txsetup':
            // the databases of the transaction writers: "txaN" never reaches its shard size, "txbN" has shards of 200 keys
            for ($t = 1; $t <= $roleArgs['writers']; $t++) {
                foreach ([TXA . $t => 1000000, TXB . $t => 200] as $name => $shardSize) {
                    noneDB::clearStaticCache();
                    $db = engine(['shardSize' => $shardSize]);
                    if ($db->count($name) === 0) {
                        $db->insert($name, ['id' => 0, 'v' => 0]);
                        $db->createFieldIndex($name, 'id');
                    }
                }
            }
            file_put_contents("$work/result.txsetup.json", json_encode(['ok' => true]));
            break;
        case 'txwriter':
            txWriterMain($roleArgs['name'], $roleArgs['t'], $roleArgs['cap']);
            break;
        case 'writer':
            writerMain($roleArgs['name'], $roleArgs['w'], $roleArgs['cap']);
            break;
        case 'reader':
            readerMain($roleArgs['name'], $roleArgs['big']);
            break;
        case 'bigwriter':
            bigWriterMain($roleArgs['name'], $roleArgs['big']);
            break;
        case 'verify':
            $writers = [];
            foreach ($roleArgs['writers'] as $w => $journal) {
                $writers[(int)$w] = $journal;
            }
            $tx = [];
            foreach ($roleArgs['tx'] ?? [] as $t => $journal) {
                $tx[(int)$t] = $journal;
            }
            file_put_contents("$work/result.verify.json", json_encode(verifyMain($roleArgs['big'], $roleArgs['whole'], $writers, $tx)));
            break;
        case 'migration':
            file_put_contents("$work/result.migration.json", json_encode(migrationCycle($roleArgs['tool'], $roleArgs['fixture'], !empty($roleArgs['kill']))));
            break;
        case 'replay':
            $state = stateDigest(replayTxJournal($roleArgs['file']));
            file_put_contents("$work/result.replay.json", json_encode(['ok' => true, 'state' => $state, 'peak' => memory_get_peak_usage()]));
            break;
    }
    exit(0);
}

if ($mode !== 'run' && $mode !== 'self-check') {
    fwrite(STDERR, "usage: php tools/soak.php run --out=DIR [--hours=24] ... | self-check --out=DIR\n");
    exit(2);
}
$out = $options['out'] ?? fail('--out=DIR is required');
@mkdir($out, 0777, true);
$out = realpath($out);
$work = $out . '/work';
removeTree($work);
mkdir($work, 0700, true);
$settings = ['out' => $out, 'work' => $work, 'secret' => bin2hex(random_bytes(32)), 'memory' => (string)($options['memory'] ?? '128M'),
    'cache' => (int)($options['cache'] ?? 16777216), 'lib' => realpath((string)($options['lib'] ?? root() . '/noneDB.php'))];
// the run's own throwaway key, kept for opening the store of a failed run (never a key of a real store)
file_put_contents("$work/secret", $settings['secret']);
chmod("$work/secret", 0600);
if (isset($options['seed'])) {
    mt_srand((int)$options['seed']);
}
if ($mode === 'self-check') {
    require $settings['lib'];
    exit(selfCheck($settings));
}
@unlink("$out/events.jsonl");
exit(supervise($settings, $options));
