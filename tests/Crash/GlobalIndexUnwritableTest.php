<?php

namespace noneDB\Tests\Crash;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * Found by the coverage scan (GlobalFieldIndex::writeGlobalFile(): its failure branch had never run): a lookup of a
 * sharded database whose global field index is lost and can't be written again throws instead of answering.
 * A lookup that cannot write the file answers as it does without one (GlobalFieldIndex::targetShardsFromGlobalIndex()).
 */
class GlobalIndexUnwritableTest extends RegressionTestCase
{
    protected function tearDown(): void
    {
        Testing::set('writeFn', null);
        parent::tearDown();
    }

    /**
     * @test docs/DURABILITY.md §3: "Checkpoints and secondary indexes are derived files: … losing or corrupting
     * one only costs a rebuild"; docs/STORAGE_FORMAT.md §6.5: "A shard without an entry is never skipped". A global
     * field index that is lost while the disk has no room for it costs the skipping of shards, never an answer:
     * reads, a unique rule and writes by that field work as they do without the file (as with a lost .kix, .fx,
     * .rx or .grx that can't be written), and the file is made again once it can be.
     */
    public function aLostGlobalFieldIndexThatCannotBeWrittenCostsNoAnswer(): void
    {
        $config = ['shardSize' => 10];
        $db = $this->db($config);
        $model = [];
        for ($i = 0; $i < 30; $i++) {
            $model[$i] = ['v' => 'v' . ($i % 5), 'u' => 'u' . $i, 'n' => $i];
        }
        $db->insert('g', array_values($model));
        $this->assertTrue($db->createFieldIndex('g', 'v')['success']);
        $this->assertSame(['ok' => true], $db->setRules('g', ['unique' => ['u']]));
        $keysOf = function (string $value) use (&$model): array {
            return array_keys(array_filter($model, function ($record) use ($value) {
                return $record['v'] === $value;
            }));
        };
        $this->assertSame($keysOf('v1'), array_column($db->find('g', ['v' => 'v1']), 'key'));
        $files = [$this->dbPath('g', 'gfx', 'v'), $this->dbPath('g', 'gfx', 'u')];
        foreach ($files as $file) {
            $this->assertFileExists($file);
            $this->assertTrue(unlink($file)); // lost (it may be at any time)
        }
        \noneDB::clearStaticCache();
        $db = $this->db($config);

        Testing::set('writeFn', function ($fp, $bytes, $path) {
            return substr((string)$path, -4) === '.gfx' ? false : fwrite($fp, $bytes);
        });
        try {
            $this->assertSame($keysOf('v1'), array_column($db->find('g', ['v' => 'v1']), 'key'), 'find by the indexed field');
            $this->assertSame(count($keysOf('v2')), $db->query('g')->where(['v' => 'v2'])->count(), 'the builder');
            $this->assertSame([], $db->find('g', ['v' => 'none']), 'a value no shard holds');
            // A unique rule looks its value up through the same index
            $refused = $db->insert('g', ['v' => 'v0', 'u' => 'u7', 'n' => 100]);
            $this->assertSame(0, $refused['n'], json_encode($refused));
            $this->assertStringContainsString('unique', $refused['error'] ?? '');
            $this->assertSame(['n' => 1, 'keys' => [30]], $db->insert('g', ['v' => 'v0', 'u' => 'u30', 'n' => 30]));
            $model[30] = ['v' => 'v0', 'u' => 'u30', 'n' => 30];
            // Writes by the field
            $this->assertSame(['n' => count($keysOf('v3'))], $db->update('g', [['v' => 'v3'], ['set' => ['seen' => true]]]));
            foreach ($keysOf('v3') as $key) {
                $model[$key]['seen'] = true;
            }
            $this->assertSame(['n' => count($keysOf('v4'))], $db->delete('g', ['v' => 'v4']));
            foreach ($keysOf('v4') as $key) {
                unset($model[$key]);
            }
        } finally {
            Testing::set('writeFn', null);
        }
        clearstatcache();
        foreach ($files as $file) {
            $this->assertFileDoesNotExist($file, 'nothing of it could be written');
        }
        // With room again: the same answers, the files made again, nothing for checkIntegrity() to report
        foreach (['the process that could not write it', 'a new process'] as $who) {
            foreach (['v0', 'v1', 'v2', 'v3', 'v4'] as $value) {
                $this->assertSame($keysOf($value), array_column($db->find('g', ['v' => $value]), 'key'), "$who, $value");
            }
            $expected = $model;
            foreach ($expected as $key => $record) {
                $expected[$key] = $record + ['key' => $key];
            }
            $this->assertSame(array_values($expected), $db->find('g', 0), $who);
            \noneDB::clearStaticCache();
            $db = $this->db($config);
        }
        clearstatcache();
        $this->assertFileExists($files[0], 'made again by a lookup');
        $report = $db->checkIntegrity('g');
        $this->assertTrue($report['ok'], json_encode($report));
    }

    /**
     * @test The lookup that makes a lost global field index again takes the exclusive lock (it upgrades the shared
     * one). When that lock can't be had within lockTimeout, the lookup ends with LOCK_FAILED (docs/CONFIGURATION.md
     * lockTimeout): it never goes on reading the shards without a lock, as it does when only the file can't be
     * written.
     */
    public function aLockThatCannotBeHadWhileTheFileIsMadeAgainEndsTheLookup(): void
    {
        $config = ['shardSize' => 10, 'lockTimeout' => 0.2];
        $db = $this->db($config);
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = ['v' => 'v' . ($i % 5), 'n' => $i];
        }
        $db->insert('g', $rows);
        $this->assertTrue($db->createFieldIndex('g', 'v')['success']);
        $this->assertTrue(unlink($this->dbPath('g', 'gfx', 'v')));
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $lockFile = $this->dbPath('g', 'lock');
        $other = null; // another holder of the lock, taken while the lookup has released its shared lock to upgrade
        $this->setFaultHook(function ($point, $context) use (&$other, $lockFile) {
            if ($point !== 'upgrade:released' || $other !== null) {
                return;
            }
            $frames = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
            if (!in_array('targetShardsFromGlobalIndex', $frames, true)) {
                return;
            }
            $other = fopen($lockFile, 'r+');
            flock($other, LOCK_EX);
        });
        try {
            $db->find('g', ['v' => 'v1']);
            $this->fail('a lookup that could not take the lock answered');
        } catch (\RuntimeException $e) {
            $this->assertSame(\noneDB::LOCK_FAILED, $e->getCode(), $e->getMessage());
        } finally {
            $this->setFaultHook(null);
            if ($other !== null) {
                flock($other, LOCK_UN);
                fclose($other);
            }
        }
        $this->assertNotNull($other, 'the lookup upgraded its lock to make the file again');
        $this->assertSame([1, 6, 11, 16, 21, 26], array_column($db->find('g', ['v' => 'v1']), 'key'), 'the lock free again');
    }

    /**
     * @test The lookup gives up only the file it could not write, never the session: when the session that would make
     * the file again can't be opened (here the state record says maintenance, docs/STORAGE_FORMAT.md §4.2 `m`:
     * MAINTENANCE_IN_PROGRESS), the lookup fails as every operation of the database does (fail-closed opening)
     */
    public function aSessionThatCannotBeOpenedWhileTheFileIsMadeAgainEndsTheLookup(): void
    {
        $config = ['shardSize' => 10];
        $db = $this->db($config);
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = ['v' => 'v' . ($i % 5), 'n' => $i];
        }
        $db->insert('g', $rows);
        $this->assertTrue($db->createFieldIndex('g', 'v')['success']);
        $this->assertTrue(unlink($this->dbPath('g', 'gfx', 'v')));
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $lockFile = $this->dbPath('g', 'lock');
        $record = null;
        $this->setFaultHook(function ($point) use (&$record, $lockFile) {
            if ($point !== 'upgrade:released' || $record !== null) {
                return;
            }
            $frames = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
            if (!in_array('targetShardsFromGlobalIndex', $frames, true)) {
                return;
            }
            // Key maintenance of another process begins while the lookup has released its shared lock to upgrade
            $record = rtrim((string)file_get_contents($lockFile, false, null, 0, 128), " \0");
            $fp = fopen($lockFile, 'r+');
            fwrite($fp, str_pad($record . ' m', 128));
            fclose($fp);
        });
        try {
            $db->find('g', ['v' => 'v1']);
            $this->fail('a lookup answered from a database whose session could not be opened');
        } catch (\RuntimeException $e) {
            $this->assertSame(\noneDB::MAINTENANCE_IN_PROGRESS, $e->getCode(), $e->getMessage());
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertNotNull($record, 'the lookup upgraded its lock to make the file again');
        $this->writeLockState('g', $record); // the maintenance is over
        $this->assertSame([1, 6, 11, 16, 21, 26], array_column($this->db($config)->find('g', ['v' => 'v1']), 'key'));
    }
}
