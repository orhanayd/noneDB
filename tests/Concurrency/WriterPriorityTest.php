<?php

namespace noneDB\Tests\Concurrency;

use noneDB\Tests\RegressionTestCase;

/**
 * writerPriority (CONFIGURATION.md, STORAGE_FORMAT.md §4.2.2) in real processes: readers that scan without pause
 * overlap their shared locks, so without a turnstile a writer may never find the LOCK free and times out. With the
 * setting on, a waiting writer holds the database's turnstile and no new reader gets the LOCK before it: every write
 * commits within lockTimeout, and the readers go on. A transaction and a join over the same two databases, each
 * taking several locks in lock-path order, never wait for each other in a circle.
 *
 * The expected values are the test's own: the records each writer reports committed (the model), the records the
 * database held before.
 */
class WriterPriorityTest extends RegressionTestCase
{
    private const RECORDS = 3000;
    private const WRITERS = 4;
    private const READERS = 8;
    private const WRITES = 15;

    /** @var string[] */
    private $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('needs proc_open');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->files = [];
        parent::tearDown();
    }

    private function turnstileDir(): string
    {
        return $this->testDbDir . '.nonedb-maintenance/turnstile';
    }

    /** A database of RECORDS records in 30 shards of 100 */
    private function seed(array $config): void
    {
        $db = $this->db($config + ['shardSize' => 100]);
        $rows = [];
        for ($i = 0; $i < self::RECORDS; $i++) {
            $rows[] = ['seed' => $i, 'pad' => str_repeat('x', 40)];
        }
        $this->assertSame(self::RECORDS, $db->insert('wp', $rows)['n']);
        $this->assertCount(30, glob($this->dbPath('wp', 'home') . 'generations/*/segments/s*.jsonl'), '30 shards');
    }

    /**
     * 4 writers inserting and 8 readers scanning the whole database: [writer outputs, reader outputs] (JSON each).
     * Process 1..WRITERS write WRITES records each and then leave a done file; the others scan until every writer is done.
     */
    private function writersAmongReaders(array $config, int $writes = self::WRITES): array
    {
        $done = $this->files[] = sys_get_temp_dir() . '/nonedb_wp_done_' . bin2hex(random_bytes(6));
        $child = $this->childDb($config);
        $writers = self::WRITERS;
        $outputs = $this->runParallel('
$i = (int)$argv[1];
$db = ' . $child . ';
$done = ' . var_export($done, true) . ';
if ($i <= ' . $writers . ') {
    usleep(300000); // the readers are scanning
    $ok = []; $failed = 0; $other = []; $slowest = 0.0;
    for ($n = 0; $n < ' . $writes . '; $n++) {
        $t = microtime(true);
        try {
            $r = $db->insert("wp", ["w" => $i, "n" => $n]);
            if (($r["n"] ?? 0) === 1) { $ok[] = $n; } else { $other[] = json_encode($r); }
        } catch (\RuntimeException $e) {
            if ($e->getCode() === \noneDB::LOCK_FAILED) { $failed++; } else { $other[] = $e->getMessage(); }
        }
        $slowest = max($slowest, microtime(true) - $t);
    }
    file_put_contents($done . "." . $i, "1");
    echo json_encode(["ok" => $ok, "failed" => $failed, "other" => $other, "slowest" => $slowest]);
    exit;
}
$scans = 0; $bad = 0; $failed = 0; $start = microtime(true);
while (microtime(true) - $start < 90) {
    $all = true;
    for ($w = 1; $w <= ' . $writers . '; $w++) {
        if (!is_file($done . "." . $w)) { $all = false; break; }
    }
    if ($all) { break; }
    try {
        $count = count($db->find("wp", 0));
        $scans++;
        if ($count < ' . self::RECORDS . ') { $bad++; }
    } catch (\RuntimeException $e) {
        $failed++;
    }
}
echo json_encode(["scans" => $scans, "bad" => $bad, "failed" => $failed]);
', self::WRITERS + self::READERS);
        for ($w = 1; $w <= self::WRITERS; $w++) {
            $this->files[] = $done . '.' . $w;
        }
        $decoded = [];
        foreach ($outputs as $i => $out) {
            $value = json_decode($out, true);
            $this->assertIsArray($value, "process $i: $out");
            $decoded[$i] = $value;
        }
        return [array_slice($decoded, 0, self::WRITERS, true), array_slice($decoded, self::WRITERS, null, true)];
    }

    /**
     * @test With writerPriority, every write of 4 writers among 8 readers that scan without pause commits within
     * lockTimeout 5 (no LOCK_FAILED), the readers keep scanning and see the whole database, and every committed
     * insert is there (the model: the writers' own reports)
     */
    public function everyWriterGetsTheLockAmongScanningReaders(): void
    {
        $config = ['writerPriority' => true, 'lockTimeout' => 5, 'shardingEnabled' => true];
        $this->seed($config);
        [$writers, $readers] = $this->writersAmongReaders($config);
        foreach ($writers as $i => $out) {
            $this->assertSame([], $out['other'], "writer $i: no other failure");
            $this->assertSame(0, $out['failed'], "writer $i: no LOCK_FAILED");
            $this->assertSame(range(0, self::WRITES - 1), $out['ok'], "writer $i: every write committed");
            $this->assertLessThan(5.0, $out['slowest'], "writer $i: within lockTimeout");
        }
        foreach ($readers as $i => $out) {
            $this->assertGreaterThan(0, $out['scans'], "reader $i made progress");
            $this->assertSame(0, $out['bad'], "reader $i saw every record");
            $this->assertSame(0, $out['failed'], "reader $i never timed out");
        }
        // The model: the seed and every committed insert, nothing else
        $db = $this->db($config);
        $expected = [];
        foreach ($writers as $i => $out) {
            foreach ($out['ok'] as $n) {
                $expected[] = "$i/$n";
            }
        }
        $found = [];
        foreach ($db->find('wp', 0) as $record) {
            if (isset($record['w'])) {
                $found[] = $record['w'] . '/' . $record['n'];
            }
        }
        sort($expected);
        sort($found);
        $this->assertSame($expected, $found);
        $this->assertSame(self::RECORDS + count($expected), $db->count('wp'));
        $this->assertFileExists($this->turnstileDir() . '/' . $this->locatorOf('wp', self::SECRET));
        $this->assertSame(0, filesize($this->turnstileDir() . '/' . $this->locatorOf('wp', self::SECRET)), 'the turnstile is never written');
    }

    /**
     * @test Without writerPriority (the default) nothing of the turnstile exists: no directory, no file, whatever
     * the processes do
     */
    public function withoutTheSettingNoTurnstileIsMade(): void
    {
        $config = ['lockTimeout' => 1, 'shardingEnabled' => true];
        $this->seed($config);
        [$writers, $readers] = $this->writersAmongReaders($config, 3);
        foreach ($writers as $i => $out) {
            $this->assertSame([], $out['other'], "writer $i: nothing but LOCK_FAILED, if anything");
        }
        foreach ($readers as $i => $out) {
            $this->assertSame(0, $out['bad'], "reader $i saw every record");
        }
        $this->assertDirectoryDoesNotExist($this->turnstileDir());
    }

    /**
     * @test A transaction over two databases and a join of the same two, in parallel processes with writerPriority:
     * both take their locks in lock-path order, each turnstile only while its LOCK is taken, so none waits for the
     * other in a circle: every transaction and every join finishes (a LOCK_FAILED at the deadline is the only failure
     * allowed), each transaction is all or nothing, and every join sees whole transactions only
     */
    public function aTransactionAndAJoinNeverDeadlock(): void
    {
        $config = ['writerPriority' => true, 'lockTimeout' => 5];
        $db = $this->db($config);
        $db->insert('left', ['t' => -1]);
        $db->insert('right', ['t' => -1]);
        $child = $this->childDb($config);
        $outputs = $this->runParallel('
$i = (int)$argv[1];
$db = ' . $child . ';
$ok = []; $failed = 0; $other = []; $bad = 0;
$start = microtime(true);
for ($n = 0; $n < 40 && microtime(true) - $start < 60; $n++) {
    try {
        if ($i <= 2) {
            $t = $i * 1000 + $n;
            $db->transaction(["left", "right"], function (\noneDB $db) use ($t) {
                $db->insert("left", ["t" => $t]);
                $db->insert("right", ["t" => $t]);
            });
            $ok[] = $t;
        } else {
            $rows = $db->query("left")->join("right", "t", "t", "pair")->get();
            foreach ($rows as $row) {
                if (!is_array($row["pair"]) || $row["pair"]["t"] !== $row["t"]) { $bad++; }
            }
            $ok[] = count($rows);
        }
    } catch (\RuntimeException $e) {
        if ($e->getCode() === \noneDB::LOCK_FAILED) { $failed++; } else { $other[] = $e->getMessage(); }
    }
}
echo json_encode(["ok" => $ok, "failed" => $failed, "other" => $other, "bad" => $bad]);
', 4);
        $committed = [];
        foreach ($outputs as $i => $out) {
            $value = json_decode($out, true);
            $this->assertIsArray($value, "process $i: $out");
            $this->assertSame([], $value['other'], "process $i: nothing but LOCK_FAILED, if anything");
            $this->assertSame(0, $value['bad'], "process $i: a join saw half a transaction");
            $this->assertSame(40, count($value['ok']) + $value['failed'], "process $i finished every operation");
            if ($i <= 2) {
                $committed = array_merge($committed, $value['ok']);
            }
        }
        // All or nothing: both databases hold exactly the committed transactions
        sort($committed);
        foreach (['left', 'right'] as $name) {
            $ts = array_values(array_filter(array_column($db->find($name, 0), 't'), function ($t) {
                return $t >= 0;
            }));
            sort($ts);
            $this->assertSame($committed, $ts, $name);
        }
    }
}
