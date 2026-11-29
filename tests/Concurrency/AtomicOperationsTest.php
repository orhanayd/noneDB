<?php

namespace noneDB\Tests\Concurrency;

use noneDB\Tests\RegressionTestCase;

/**
 * Read-modify-write operations select and write under one exclusive lock (v4.1 SPEC §3-§5): real processes
 * at once lose no increment, insert no duplicate through upsert, claim no job twice. The two experiments that
 * motivated them, with find() + update() and exists() + insert(), lost 1500 of 2000 increments and inserted 203
 * records for 200 e-mails on 4.0.
 */
class AtomicOperationsTest extends RegressionTestCase
{
    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 50]],
        ];
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function concurrentIncrementsAreNeverLost(array $config): void
    {
        $db = $this->db($config);
        $rows = [];
        for ($i = 0; $i < 120; $i++) {
            $rows[] = ['name' => 'c' . $i, 'v' => 0];
        }
        $db->insert('counters', $rows);
        $child = $this->childDb($config);
        // Each process: 300 increments of c7 (facade), 200 of c100 (builder), 100 decrements of c7 by 2
        $out = $this->runParallel("\$db = $child;
            for (\$i = 0; \$i < 300; \$i++) { \$r = \$db->increment('counters', ['name' => 'c7'], 'v'); if (\$r !== ['n' => 1]) { echo json_encode(\$r); exit(1); } }
            for (\$i = 0; \$i < 200; \$i++) { \$db->query('counters')->where(['name' => 'c100'])->increment('v'); }
            for (\$i = 0; \$i < 100; \$i++) { \$db->decrement('counters', ['name' => 'c7'], 'v', 2); }
            echo 'ok';", 4);
        $this->assertSame([1 => 'ok', 2 => 'ok', 3 => 'ok', 4 => 'ok'], $out);
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame(4 * 300 - 4 * 100 * 2, $db->first('counters', ['name' => 'c7'])['v']);
        $this->assertSame(4 * 200, $db->first('counters', ['name' => 'c100'])['v']);
        $this->assertSame(0, $db->sum('counters', 'v', ['name' => ['$nin' => ['c7', 'c100']]]));
        $this->assertCount(120, $db->find('counters', 0));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function concurrentUpsertsInsertEachRecordOnce(array $config): void
    {
        $child = $this->childDb($config);
        // 4 processes upsert the same 150 e-mails: the first one in inserts, the others count a visit
        $out = $this->runParallel("\$db = $child;
            for (\$i = 0; \$i < 150; \$i++) {
                \$r = \$db->update('users', [['email' => \"u\$i@x\"], ['setOnInsert' => ['first' => (int)\$argv[1]], 'inc' => ['visits' => 1]]], ['upsert' => true]);
                if ((\$r['n'] ?? 0) !== 1 && !isset(\$r['upserted'])) { echo \"u\$i@x: \" . json_encode(\$r); exit(1); }
            }
            echo 'ok';", 4);
        $this->assertSame([1 => 'ok', 2 => 'ok', 3 => 'ok', 4 => 'ok'], $out, 'every process made its 150 upserts');
        \noneDB::clearStaticCache();
        $all = $this->db($config)->find('users', 0);
        $this->assertCount(150, $all);
        $this->assertCount(150, array_unique(array_column($all, 'email')));
        foreach ($all as $record) {
            $this->assertSame(4, $record['visits'], $record['email'] . ': every upsert counted once');
            $this->assertContains($record['first'], [1, 2, 3, 4]);
        }
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function concurrentInsertsNeverDuplicateAUniqueValue(array $config): void
    {
        $db = $this->db($config);
        $this->assertSame(['ok' => true], $db->setRules('users', ['unique' => ['email']]));
        // 4 processes insert the same 120 e-mails (two forward, two backward): each one is inserted once, every
        // other attempt is refused with the rule's message; each process reports the inserts it made
        $out = $this->runParallel('$db = ' . $this->childDb($config) . ';' . <<<'PHP'
            $me = (int)$argv[1];
            $mine = 0;
            $ids = $me % 2 === 0 ? range(119, 0, -1) : range(0, 119);
            foreach ($ids as $i) {
                $r = $db->insert('users', ['email' => "u$i@x", 'by' => $me]);
                if (isset($r['error'])) {
                    if ($r !== ['n' => 0, 'error' => "unique: 'email' already holds \"u$i@x\""]) { echo json_encode($r); exit(1); }
                } elseif (array_keys($r) === ['n', 'keys'] && $r['n'] === 1 && count($r['keys']) === 1) {
                    $mine++;
                } else {
                    echo json_encode($r); exit(1);
                }
            }
            echo $mine;
            PHP, 4);
        \noneDB::clearStaticCache();
        $all = $this->db($config)->find('users', 0);
        $this->assertCount(120, $all);
        $this->assertCount(120, array_unique(array_column($all, 'email')));
        $this->assertSame([1, 2, 3, 4], array_keys($out));
        foreach ($out as $process => $count) {
            $this->assertMatchesRegularExpression('/^\d+$/', $count, "process $process: $count");
            $this->assertCount((int)$count, array_filter($all, function ($r) use ($process) {
                return $r['by'] === $process;
            }), "process $process");
        }
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function concurrentWorkersNeverClaimAJobTwice(array $config): void
    {
        $db = $this->db($config);
        $jobs = [];
        for ($i = 0; $i < 160; $i++) {
            $jobs[] = ['job' => $i, 'status' => 'pending', 'priority' => $i % 7];
        }
        $db->insert('jobs', $jobs);
        $child = $this->childDb($config);
        // Each worker takes the pending job of the highest priority until none is left
        $out = $this->runParallel("\$db = $child; \$mine = [];
            while ((\$job = \$db->query('jobs')->where(['status' => 'pending'])->sort('priority', 'desc')
                    ->findOneAndUpdate(['set' => ['status' => 'taken', 'by' => (int)\$argv[1]]], ['return' => 'after'])) !== null) {
                if (\$job['status'] !== 'taken') { echo 'not taken'; exit(1); }
                \$mine[] = \$job['job'];
            }
            echo json_encode(\$mine);", 4);
        $claimed = [];
        foreach ($out as $worker => $json) {
            $mine = json_decode($json, true);
            $this->assertIsArray($mine, "worker $worker: $json");
            foreach ($mine as $job) {
                $this->assertFalse(isset($claimed[$job]), "job $job claimed by $worker and " . ($claimed[$job] ?? '-'));
                $claimed[$job] = $worker;
            }
        }
        $this->assertCount(160, $claimed);
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame(0, $db->count('jobs', ['status' => 'pending']));
        foreach ($db->find('jobs', 0) as $record) {
            $this->assertSame($claimed[$record['job']], $record['by'], 'job ' . $record['job']);
        }
    }
}
