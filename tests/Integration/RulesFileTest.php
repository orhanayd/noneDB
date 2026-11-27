<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * The rules file (STORAGE_FORMAT.md §5.1, §10.1; v4.1 SPEC §9.4): fail closed for writes when damaged or of an
 * unknown version, never for reads; reported by checkIntegrity() and getMetrics(); carried by the switch to shards,
 * backup() and restore(); a damaged one in a backup is refused.
 */
class RulesFileTest extends RegressionTestCase
{
    /** @var string[] backup directories outside dbDir */
    private $outside = [];

    protected function tearDown(): void
    {
        foreach ($this->outside as $dir) {
            if (is_dir($dir)) {
                $this->removeDirectoryTree($dir);
            }
        }
        parent::tearDown();
    }

    private function backupDir(): string
    {
        return $this->outside[] = sys_get_temp_dir() . '/nonedb_rules_backup_' . bin2hex(random_bytes(6));
    }

    private function rulesFile(string $db): string
    {
        return $this->dbPath($db, 'gen') . 'rules';
    }

    private function expectCode(int $code, callable $call, string $label): void
    {
        try {
            $call();
            $this->fail("$label: no exception");
        } catch (\RuntimeException $e) {
            $this->assertSame($code, $e->getCode(), "$label: " . $e->getMessage());
        }
    }

    /**
     * @test
     */
    public function aDamagedRulesFileStopsWritesNotReads(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('r', [['e' => 'a'], ['e' => 'b']]);
        $db->setRules('r', ['unique' => ['e']]);
        $valid = file_get_contents($this->rulesFile('r'));
        // (the last one: a record with a checksum that fits and a member no rules have, as no setRules() writes it)
        $sealedOther = $this->sealRecord(['magic' => 'NONEDB4', 'kind' => 'rules', 'v' => 1, 'unique' => 'e', 'ttl' => null, 'schema' => null]);
        foreach (['damaged' => substr($valid, 0, -5) . "x\"}\n", 'empty' => '', 'not sealed' => "{\"magic\":\"NONEDB4\",\"kind\":\"rules\"}\n", 'sealed, no rules' => $sealedOther] as $label => $bytes) {
            file_put_contents($this->rulesFile('r'), $bytes);
            \noneDB::clearStaticCache();
            $db = $this->db(['shardingEnabled' => false]);
            // Reads work
            $this->assertSame(['a', 'b'], array_column($db->find('r', 0), 'e'), $label);
            $this->assertSame(2, $db->count('r'), $label);
            // Writes, getRules() and dropping a field index are refused
            $this->expectCode(\noneDB::FORMAT_DAMAGED, function () use ($db) {
                $db->insert('r', ['e' => 'c']);
            }, "$label insert");
            $this->expectCode(\noneDB::FORMAT_DAMAGED, function () use ($db) {
                $db->update('r', [['e' => 'a'], ['set' => ['x' => 1]]]);
            }, "$label update");
            $this->expectCode(\noneDB::FORMAT_DAMAGED, function () use ($db) {
                $db->delete('r', ['e' => 'a']);
            }, "$label delete");
            $this->expectCode(\noneDB::FORMAT_DAMAGED, function () use ($db) {
                $db->getRules('r');
            }, "$label getRules");
            $this->assertSame(['a', 'b'], array_column($db->find('r', 0), 'e'), "$label: nothing written");
            // Reported, not thrown
            $report = $db->checkIntegrity('r');
            $this->assertSame(['ok' => false, 'file' => 'invalid', 'violations' => []], $report['rules'], $label);
            $this->assertFalse($report['ok'], "$label: rules that can't be read are no database in order (SPEC §9.4)");
            $this->assertSame([[], [], [], false, 2], [$report['badLines'], $report['tornTail'], $report['indexMismatches'], $report['pendingRecovery'], $report['records']], "$label: the data is sound, and the report says so");
            $this->assertSame('invalid', $db->getMetrics('r')['database']['rules'], $label);
            // what getMetrics() keeps of the check: not ok, and none of the issues it counts (OPERATIONS.md §1.1)
            $summary = $db->getMetrics('r')['database']['integrity'];
            $this->assertSame(['r', false, 2, 0], [$summary['database'], $summary['ok'], $summary['records'], $summary['issues']], $label);
            // setRules() writes them again
            $this->assertSame(['ok' => true], $db->setRules('r', ['unique' => ['e']]), $label);
            $this->assertSame(['n' => 0, 'error' => 'unique: \'e\' already holds "a"'], $db->insert('r', ['e' => 'a']), $label);
        }
    }

    /**
     * @test
     */
    public function rulesOfAnUnknownVersionStopWrites(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('v', ['e' => 1]);
        file_put_contents($this->dbPath('v', 'gen') . 'rules', $this->sealRecord(['magic' => 'NONEDB4', 'kind' => 'rules', 'v' => 2, 'unique' => [], 'ttl' => null, 'schema' => null]));
        \noneDB::clearStaticCache();
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame(1, $db->count('v'));
        $this->expectCode(\noneDB::UNSUPPORTED_FORMAT, function () use ($db) {
            $db->insert('v', ['e' => 2]);
        }, 'insert');
        $this->expectCode(\noneDB::UNSUPPORTED_FORMAT, function () use ($db) {
            $db->getRules('v');
        }, 'getRules');
        $report = $db->checkIntegrity('v');
        $this->assertSame(['ok' => false, 'file' => 'unsupported', 'violations' => []], $report['rules']);
        $this->assertFalse($report['ok'], 'rules of a version this library does not know: not in order');
        $this->assertSame([[], [], [], false, 1], [$report['badLines'], $report['tornTail'], $report['indexMismatches'], $report['pendingRecovery'], $report['records']]);
    }

    /**
     * @test
     */
    public function checkIntegrityReportsRecordsThatBreakTheRules(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('i', [['e' => 'a', 'n' => 'x'], ['e' => 'b', 'n' => 'y']]);
        $this->assertSame(['ok' => true], $db->setRules('i', ['unique' => ['e'], 'schema' => ['fields' => ['n' => ['type' => 'string']]]]));
        $report = $db->checkIntegrity('i');
        $this->assertSame(['ok' => true, 'file' => 'valid', 'violations' => []], $report['rules']);
        $this->assertTrue($report['ok'], 'rules that hold');
        $this->assertSame('valid', $db->getMetrics('i')['database']['rules']);
        // An engine that doesn't know rules (4.0.0) appends records that break them: reported, and "ok" is false
        // (SPEC §9.4) although every line decodes and every index fits
        file_put_contents($this->dbPath('i', 'data'), '{"e":"a","n":5,"key":2}' . "\n" . '{"e":"c","n":"z","key":3}' . "\n", FILE_APPEND);
        \noneDB::clearStaticCache();
        $db = $this->db(['shardingEnabled' => false]);
        $report = $db->checkIntegrity('i');
        $this->assertSame(['ok' => false, 'file' => 'valid', 'violations' => [
            ['rule' => 'unique', 'error' => "unique: 'e' holds a value more than once, or a value that isn't a scalar", 'violations' => 1, 'keys' => [2]],
            ['rule' => 'schema', 'error' => "schema: record 2: 'n' must be of type string", 'violations' => 1, 'keys' => [2]],
        ]], $report['rules']);
        $this->assertFalse($report['ok']);
        $this->assertSame([[], [], [], false, 4], [$report['badLines'], $report['tornTail'], $report['indexMismatches'], $report['pendingRecovery'], $report['records']], 'nothing else is wrong');
        $summary = $db->getMetrics('i')['database']['integrity'];
        $this->assertSame(['i', false, 4, 0], [$summary['database'], $summary['ok'], $summary['records'], $summary['issues']]);
        $this->assertSame(['name' => 'ghost', 'exists' => false], $db->getMetrics('ghost')['database']);

        // One broken rule is enough, either of them; with the records in order again the database is
        foreach (['unique' => [['delete', 2], ['append', '{"e":"c","n":"w","key":4}']], 'schema' => [['delete', 4], ['append', '{"e":"d","n":7,"key":5}']]] as $rule => $steps) {
            foreach ($steps as [$what, $arg]) {
                if ($what === 'delete') {
                    $this->assertSame(['n' => 1], $db->delete('i', ['key' => $arg]));
                    $this->assertTrue($db->checkIntegrity('i')['ok'], "after the record that broke the rules is gone ($rule)");
                } else {
                    file_put_contents($this->dbPath('i', 'data'), $arg . "\n", FILE_APPEND);
                    \noneDB::clearStaticCache();
                    $db = $this->db(['shardingEnabled' => false]);
                }
            }
            $report = $db->checkIntegrity('i');
            $this->assertSame([$rule], array_column($report['rules']['violations'], 'rule'), "only the $rule rule is broken");
            $this->assertFalse($report['ok'], $rule);
        }
        // A damaged line besides the broken rule: both are in the report, and neither makes up for the other
        file_put_contents($this->dbPath('i', 'data'), "{not json}\n", FILE_APPEND);
        \noneDB::clearStaticCache();
        $report = $this->db(['shardingEnabled' => false])->checkIntegrity('i');
        $this->assertCount(1, $report['badLines']);
        $this->assertSame(['schema'], array_column($report['rules']['violations'], 'rule'));
        $this->assertFalse($report['ok']);
    }

    /**
     * @test A restore verifies its generation with the same check, but asks it for what a restore needs (the rules
     * file can be read, the counts, the next key), not for `ok`: a backup of a database whose records break a rule
     * holds what the database held, and comes back as it was
     */
    public function aBackupOfRecordsThatBreakARuleIsRestoredAsItIs(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('rb', [['e' => 'a'], ['e' => 'b']]);
        $this->assertSame(['ok' => true], $db->setRules('rb', ['unique' => ['e']]));
        file_put_contents($this->dbPath('rb', 'data'), '{"e":"a","key":2}' . "\n", FILE_APPEND); // behind the rules' back
        \noneDB::clearStaticCache();
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertFalse($db->checkIntegrity('rb')['ok']);
        $dir = $this->backupDir();
        $db->backup('rb', $dir);
        $this->assertSame(['n' => 1], $db->delete('rb', ['key' => 2]));
        $this->assertTrue($db->checkIntegrity('rb')['ok']);
        $db->restore($dir, 'rb');
        $this->assertSame(['a', 'b', 'a'], array_column($db->find('rb', 0), 'e'), 'the records of the backup, the one that breaks the rule too');
        $report = $db->checkIntegrity('rb');
        $this->assertSame([['rule' => 'unique', 'error' => "unique: 'e' holds a value more than once, or a value that isn't a scalar", 'violations' => 1, 'keys' => [2]]], $report['rules']['violations']);
        $this->assertFalse($report['ok']);
    }

    /**
     * @test
     */
    public function rulesGoWithTheSwitchToShardsBackupAndRestore(): void
    {
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 4]);
        $db->insert('b', [['e' => 'a'], ['e' => 'b']]);
        $rules = ['unique' => ['e'], 'ttl' => null, 'schema' => ['required' => ['e']]];
        $this->assertSame(['ok' => true], $db->setRules('b', $rules));
        $bytes = file_get_contents($this->rulesFile('b'));
        $db->insert('b', [['e' => 'c'], ['e' => 'd'], ['e' => 'e']]); // switches to shards after this write
        $this->assertTrue($db->getShardInfo('b')['sharded']);
        $this->assertSame($bytes, file_get_contents($this->rulesFile('b')), 'the switch copied the file byte for byte');
        $this->assertSame($rules, $db->getRules('b'));
        $this->assertSame(['n' => 0, 'error' => 'unique: \'e\' already holds "a"'], $db->insert('b', ['e' => 'a']));
        // backup: the file is listed; restore: the rules come back with the data
        $dir = $this->backupDir();
        $db->backup('b', $dir);
        $manifest = json_decode(file_get_contents($dir . '/manifest.json'), true);
        $this->assertContains('generations/' . $manifest['generation'] . '/rules', array_column($manifest['files'], 'path'));
        $db->setRules('b', []);
        $this->assertSame(['n' => 1, 'keys' => [5]], $db->insert('b', ['e' => 'a']));
        $db->delete('b', ['key' => 5]);
        $db->restore($dir, 'b');
        $this->assertSame($rules, $db->getRules('b'));
        $this->assertSame(['n' => 0, 'error' => 'unique: \'e\' already holds "a"'], $db->insert('b', ['e' => 'a']));
        $this->assertSame(['ok' => true, 'file' => 'valid', 'violations' => []], $db->checkIntegrity('b')['rules']);
        // A backup taken without rules removes them on restore
        $db->setRules('b', []);
        $plain = $this->backupDir();
        $db->backup('b', $plain);
        $db->setRules('b', $rules);
        $db->restore($plain, 'b');
        $this->assertSame(['unique' => [], 'ttl' => null, 'schema' => null], $db->getRules('b'));
    }

    /**
     * @test
     */
    public function aBackupWithDamagedRulesIsRefused(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('d', ['e' => 1]);
        $db->setRules('d', ['unique' => ['e']]);
        $dir = $this->backupDir();
        $db->backup('d', $dir);
        // Damage the backup's rules and fix the manifest's checksums for it: the manifest can't tell
        $manifest = json_decode(file_get_contents($dir . '/manifest.json'), true);
        $path = 'generations/' . $manifest['generation'] . '/rules';
        $bad = "{\"magic\":\"NONEDB4\",\"kind\":\"rules\",\"v\":1}\n";
        file_put_contents($dir . '/' . $path, $bad);
        foreach ($manifest['files'] as $i => $file) {
            if ($file['path'] === $path) {
                $manifest['files'][$i]['size'] = strlen($bad);
                $manifest['files'][$i]['sha256'] = hash('sha256', $bad);
            }
        }
        unset($manifest['checksum']);
        file_put_contents($dir . '/manifest.json', $this->sealRecord($manifest));
        $db->setRules('d', []);
        $before = $db->find('d', 0);
        $this->expectCode(\noneDB::RESTORE_REFUSED, function () use ($db, $dir) {
            $db->restore($dir, 'd');
        }, 'restore');
        $this->assertSame($before, $db->find('d', 0));
        $this->assertSame(['unique' => [], 'ttl' => null, 'schema' => null], $db->getRules('d'), 'nothing changed');
    }
}
