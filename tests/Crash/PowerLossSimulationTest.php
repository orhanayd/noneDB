<?php

namespace noneDB\Tests\Crash;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\CacheCoherence;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * What a power loss without fsync can leave behind (plan "Güvence modeli" L3: best effort, no guarantee):
 * renamed files that are empty, a lock record of zero bytes, a data file extended with zero bytes, a
 * buffer that lost its content. The database must open without an exception, return what survived, and
 * keep working; checkIntegrity() tells what it found.
 *
 * And what a transaction can leave in the lock file (docs/STORAGE_FORMAT.md §4.2.1, §7.4), written by the test's own
 * codec of the area: every state of the table of §4.2.1, journals that end in the middle, files that are not what
 * their lines say.
 */
class PowerLossSimulationTest extends RegressionTestCase
{
    private function build(string $name, array $config): \noneDB
    {
        $db = $this->db($config);
        $db->createFieldIndex($name, 'c');
        $db->createSpatialIndex($name, 'loc');
        $db->insert($name, array_map(function ($n) {
            return ['n' => $n, 'c' => 'c' . ($n % 3), 'loc' => ['type' => 'Point', 'coordinates' => [$n, $n / 2]]];
        }, range(0, 13)));
        $db->delete($name, ['n' => 4]);
        $db->update($name, [['n' => 5], ['set' => ['c' => 'upd']]]);
        return $db;
    }

    /** Expected state: n => c */
    private function expected(): array
    {
        $rows = [];
        foreach (range(0, 13) as $n) {
            if ($n !== 4) {
                $rows[$n] = $n === 5 ? 'upd' : 'c' . ($n % 3);
            }
        }
        return $rows;
    }

    private function assertState(string $name, array $config, string $case): void
    {
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $all = $db->find($name, 0);
        $this->assertSame($this->expected(), array_column($all, 'c', 'n'), "$case: records");
        $this->assertSame(count($all), $db->count($name), "$case: count");
        foreach (['c0', 'c1', 'c2', 'upd'] as $c) {
            $scan = array_values(array_filter($all, function ($r) use ($c) {
                return $r['c'] === $c;
            }));
            $this->assertSame(array_column($scan, 'key'), array_column($db->find($name, ['c' => $c]), 'key'), "$case: field index $c");
        }
        $box = array_column($db->withinBBox($name, 'loc', 0, 0, 6, 3), 'key');
        sort($box);
        $expectedBox = [];
        foreach ($all as $r) {
            if ($r['loc']['coordinates'][0] <= 6 && $r['loc']['coordinates'][1] <= 3) {
                $expectedBox[] = $r['key'];
            }
        }
        sort($expectedBox);
        $this->assertSame($expectedBox, $box, "$case: spatial index");
        $db->insert($name, ['n' => 100, 'c' => 'new', 'loc' => ['type' => 'Point', 'coordinates' => [1, 1]]]);
        $new = $db->find($name, ['c' => 'new'])[0]['key'];
        // build() assigned keys 0..13 (key 4 deleted): nothing was lost, so the next key is 14
        $this->assertSame(14, $new, "$case: no key reused, none skipped");
        $this->assertTrue($db->checkIntegrity($name)['ok'], "$case: consistent afterwards");
    }

    /** Files of a database whose path relative to its directory matches $pattern */
    private function filesOf(string $name, string $pattern): array
    {
        $home = $this->dbPath($name, 'home');
        return array_values(array_map(
            function ($f) use ($home) {
                return $home . $f;
            },
            array_filter($this->dbFiles($name), function ($f) use ($pattern) {
                return preg_match($pattern, $f) === 1;
            })
        ));
    }

    /** @test */
    public function emptyOrGarbledDerivedFiles(): void
    {
        $this->withoutCacheCheck('empties and garbles derived files');
        // Derived index files of the active generation (docs/STORAGE_FORMAT.md 5.1): segments/*.kix,
        // indexes/*.fx, indexes/*.gfx, spatial/*.rx, spatial/*.grx; the index list indexes.json; the identity
        // record FORMAT (holds the creation time; repaired from the generation's metadata, 8.3)
        $cases = [
            'empty key indexes' => '#^generations/[0-9]+/segments/[^/]+\.kix$#',
            'empty field indexes' => '#^generations/[0-9]+/indexes/[^/]+\.fx$#',
            'empty global field index' => '#^generations/[0-9]+/indexes/[^/]+\.gfx$#',
            'empty spatial indexes' => '#^generations/[0-9]+/spatial/[^/]+\.rx$#',
            'empty global spatial index' => '#^generations/[0-9]+/spatial/[^/]+\.grx$#',
            'empty index list' => '#^generations/[0-9]+/indexes\.json$#',
            'empty FORMAT' => '#^FORMAT$#',
        ];
        foreach ([['shardingEnabled' => false], ['shardSize' => 5]] as $config) {
            foreach ($cases as $case => $pattern) {
                $sharded = isset($config['shardSize']);
                if (!$sharded && strpos($case, 'global') !== false) {
                    continue; // global indexes exist only for sharded databases
                }
                $this->cleanTestDirectory();
                $name = 'pl';
                $this->build($name, $config);
                $files = $this->filesOf($name, $pattern);
                // one per segment (3 shards), or one per database
                $this->assertCount(
                    $sharded && in_array($case, ['empty key indexes', 'empty field indexes', 'empty spatial indexes'], true) ? 3 : 1,
                    $files,
                    "$case: the files this case empties exist"
                );
                foreach ($files as $file) {
                    file_put_contents($file, '');
                }
                $this->assertState($name, $config, $case . ' ' . json_encode($config));
            }
        }
    }

    /** @test */
    public function unreadableMetaKeepsTheRecordedShardSize(): void
    {
        // Shard 1 holds only tombstone 14 after compaction: the keys fit every shard size from 10 to 14, the
        // configured 12 too; the size the database was created with decides
        $db = $this->db(['shardSize' => 10]);
        $db->insert('pz', array_map(function ($n) {
            return ['n' => $n];
        }, range(0, 14)));
        $db->query('pz')->where(['n' => ['$gte' => 10]])->delete();
        $db->compact('pz');
        file_put_contents($this->dbPath('pz', 'shards'), '');
        \noneDB::clearStaticCache();
        $db = $this->db(['shardSize' => 12]);
        $this->assertSame(range(0, 9), array_column($db->find('pz', 0), 'n'));
        $meta = json_decode(file_get_contents($this->dbPath('pz', 'shards')), true);
        $this->assertSame(10, $meta['shardSize']);
        $db->insert('pz', ['n' => 'next']);
        $this->assertSame(15, $db->find('pz', ['n' => 'next'])[0]['key']);
        $this->assertTrue($db->checkIntegrity('pz')['ok']);
    }

    /** @test */
    public function emptyOrGarbledMeta(): void
    {
        foreach (['', '{"kind":"shards","v":1,"shard', "\0\0\0\0"] as $content) {
            $this->cleanTestDirectory();
            $this->build('plm', ['shardSize' => 5]);
            file_put_contents($this->dbPath('plm', 'shards'), $content);
            $this->assertState('plm', ['shardSize' => 5], 'meta ' . json_encode($content));
        }
    }

    /** @test */
    public function zeroedLockRecord(): void
    {
        foreach ([['shardingEnabled' => false], ['shardSize' => 5]] as $config) {
            $this->cleanTestDirectory();
            $this->build('pll', $config);
            \noneDB::clearStaticCache();
            file_put_contents($this->dbPath('pll', 'lock'), str_repeat("\0", 128));
            $this->assertState('pll', $config, 'zeroed lock ' . json_encode($config));
        }
    }

    /** @test */
    public function dataFileExtendedWithZeroBytes(): void
    {
        // The file size reached the disk, the appended bytes didn't: a tail of NUL bytes
        foreach ([['shardingEnabled' => false], ['shardSize' => 5]] as $config) {
            $this->cleanTestDirectory();
            $this->build('plz', $config);
            $data = $config === ['shardSize' => 5] ? $this->dbPath('plz', 'data', 2) : $this->dbPath('plz', 'data');
            clearstatcache();
            $offset = filesize($data);
            file_put_contents($data, str_repeat("\0", 4096), FILE_APPEND);
            $this->assertState('plz', $config, 'NUL tail ' . json_encode($config));
            // The insert of assertState() cut the NUL bytes: kept in recovery/q.{main|s2}.{offset}.4096.{sha256}.bin
            $cuts = array_values(array_filter($this->db()->getRecoveryLog('plz'), function ($e) {
                return $e['action'] === 'cut-tail';
            }));
            $this->assertCount(1, $cuts, 'the cut tail was quarantined');
            $expected = 'q.' . ($config === ['shardSize' => 5] ? 's2' : 'main') . '.' . $offset . '.4096.' . hash('sha256', str_repeat("\0", 4096)) . '.bin';
            $this->assertSame($expected, $cuts[0]['quarantine']);
            $this->assertSame(str_repeat("\0", 4096), file_get_contents($this->dbPath('plz', 'quarantine') . $expected));
        }
    }

    /** @test */
    public function zeroBytesFollowedByACompleteLine(): void
    {
        // A NUL region in front of a line that did reach the disk (the line is recovered)
        $this->build('pln', ['shardingEnabled' => false]);
        $data = $this->dbPath('pln', 'data');
        file_put_contents($data, str_repeat("\0", 300) . '{"n":50,"c":"late","loc":{"type":"Point","coordinates":[1,1]},"key":14}' . "\n", FILE_APPEND);
        \noneDB::clearStaticCache();
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame(['late'], array_column($db->find('pln', ['key' => 14]), 'c'));
        $this->assertSame('salvaged', $db->getRecoveryLog('pln')[0]['action']);
        $db->insert('pln', ['n' => 51, 'c' => 'after']);
        $this->assertSame(15, $db->find('pln', ['c' => 'after'])[0]['key']);
    }

    /** @test */
    public function emptyBufferAndInterruptedFlush(): void
    {
        $db = $this->db(['bufferEnabled' => true]);
        $db->insert('plb', ['n' => 1]);
        $db->flush('plb');
        $buffer = $this->dbPath('plb', 'buffer');
        file_put_contents($buffer, '');
        file_put_contents($this->dbPath('plb', 'flushing', 1), '');
        \noneDB::clearStaticCache();
        $db = $this->db(['bufferEnabled' => true]);
        $this->assertSame([1], array_column($db->find('plb', 0), 'n'));
        $db->insert('plb', ['n' => 2]);
        $db->flush('plb');
        $this->assertSame([1, 2], array_column($db->find('plb', 0), 'n'));
        $this->assertSame([], glob($this->dbPath('plb', 'gen') . 'buffer/flushing.*'));
    }
    /** What can stand where the state record of the lock file was (STORAGE_FORMAT.md §4.2: new, or damaged) */
    public static function lostStateRecords(): array
    {
        return [
            'an empty lock file' => [''],
            'a record of NUL bytes' => [str_repeat("\0", 128)],
            'a record of spaces' => [str_repeat(' ', 128)],
            'a record that is none' => [str_pad('7:nothex b', 128)],
            'a record with an unknown flag' => [str_pad('7:0a1b2c3d q', 128)],
        ];
    }

    /**
     * @test Records acknowledged into the write buffer survive the loss of the state record, which alone said that
     * the buffer holds something (flag "b", §4.2): the session that replaces the record finds the buffer files and
     * sets the flag, and the records are flushed before anything is read or written
     * @dataProvider lostStateRecords
     */
    public function bufferedRecordsSurviveALostStateRecord(string $record): void
    {
        foreach ([['shardingEnabled' => false], ['shardSize' => 3]] as $layout) {
            // the records wait in pending.jsonl, or in the file of a flush that was interrupted
            foreach (['pending', 'flushing'] as $where) {
                $this->cleanTestDirectory();
                $buffered = $this->db($layout + ['bufferEnabled' => true]);
                $this->assertSame(1, $buffered->insert('pb', ['x' => 0])['n']);
                $this->assertSame(3, $buffered->insert('pb', [['x' => 1], ['x' => 2], ['x' => 3]])['n']);
                $pending = $this->dbPath('pb', 'buffer');
                $this->assertFileExists($pending, 'acknowledged into the buffer');
                $this->assertContains('b', $this->lockState('pb')['flags']);
                unset($buffered);
                \noneDB::clearStaticCache();
                if ($where === 'flushing') {
                    rename($pending, $this->dbPath('pb', 'flushing', 0)); // a flush renames the buffer first, then appends (§5.2)
                }
                file_put_contents($this->dbPath('pb', 'lock'), $record);
                $label = json_encode($layout) . " / $where";

                $db = $this->db($layout);
                $this->assertSame(4, $db->count('pb'), "$label: the four records were acknowledged");
                $this->assertSame([0, 1, 2, 3], array_column($db->find('pb', 0), 'x', 'key'), $label);
                $this->assertSame([], glob($this->dbPath('pb', 'gen') . 'buffer/*.jsonl') ?: [], "$label: flushed");
                $this->assertNotContains('b', $this->lockState('pb')['flags'], $label);
                $this->assertSame(['n' => 1, 'keys' => [4]], $db->insert('pb', ['x' => 9]), "$label: the next key follows theirs");
                $this->assertTrue($db->checkIntegrity('pb')['ok'], $label);
            }

            // the first session after the loss is a write: the buffered records come first all the same
            $this->cleanTestDirectory();
            $buffered = $this->db($layout + ['bufferEnabled' => true]);
            $this->assertSame(2, $buffered->insert('pb', [['x' => 0], ['x' => 1]])['n']);
            unset($buffered);
            \noneDB::clearStaticCache();
            file_put_contents($this->dbPath('pb', 'lock'), $record);
            $db = $this->db($layout);
            $this->assertSame(['n' => 1, 'keys' => [2]], $db->insert('pb', ['x' => 9]), json_encode($layout) . ': a write after the loss');
            $this->assertSame([0, 1, 9], array_column($db->find('pb', 0), 'x'), json_encode($layout));

            // nothing in the buffer: the new record gets no flag (and no directory is listed for it again)
            $this->cleanTestDirectory();
            $this->assertSame(1, $this->db($layout)->insert('pb', ['x' => 0])['n']);
            \noneDB::clearStaticCache();
            file_put_contents($this->dbPath('pb', 'lock'), $record);
            $this->assertSame(1, $this->db($layout)->count('pb'));
            $this->assertSame([], $this->lockState('pb')['flags'], json_encode($layout) . ': no buffer, no flag');
        }
    }

    // ------------------------------------------------------------------ the transaction area of the lock file

    private const TXN = '5f1c0a2be7d94c36a8b1f0e2d3c4b5a6';

    /**
     * The id of the transaction a test leaves (leaveTransaction()) and whose marker it makes: TXN, or one made of the
     * databases of a committed transaction (txnOf()), which its marker's record has to match (§7.4)
     */
    private $txn = self::TXN;

    /** The id of a transaction over the databases $names of the key $key (§7.4), with TXN's first half */
    private function txnOf(array $names, string $key = self::SECRET): string
    {
        return Formats::transactionId(array_map(function ($name) use ($key) {
            return $this->locatorOf($name, $key);
        }, $names), substr(self::TXN, 0, 16));
    }

    /** Layouts of the databases the transaction states are put on: the settings, and the shard of key 1 and of key 12 */
    public static function transactionLayouts(): array
    {
        return ['one file' => [['shardingEnabled' => false], null, null], 'shards' => [['shardSize' => 5], 0, 2]];
    }

    /**
     * Put on disk what a transaction killed before its commit leaves behind in the database build() made: the lines it
     * had appended (key 1 rewritten with c "TXN", key 12 rewritten with c "TXN2": updates change no counter), and the
     * lock file with the record, the header and a line per file, each as $with says.
     * @param array $with 'record' => the flags after the state ("m": pending), 'epoch' => the header's (default: the
     *                    record's), 'generation' => the header's, 'header' => its bytes, 'lines' => the journal lines
     *                    (default: an "f" line per file appended to), 'after' => bytes after the lines' end,
     *                    'appends' => false: nothing is appended to the data files, 'crc' => true: one digit of
     *                    the header's checksum is another one (everything else of it is as it has to be)
     * @return array [segment => [data file, its size before, the bytes appended]]
     */
    private function leaveTransaction(string $name, ?int $shardOfKey1, ?int $shardOfKey12, array $with = []): array
    {
        \noneDB::clearStaticCache(); // nothing of the database is held, no handle is open
        $appends = [
            [$shardOfKey1, '{"n":1,"c":"TXN","loc":{"type":"Point","coordinates":[1,0.5]},"key":1}' . "\n"],
            [$shardOfKey12, '{"n":12,"c":"TXN2","loc":{"type":"Point","coordinates":[12,6]},"key":12}' . "\n"],
        ];
        $files = [];
        $lines = '';
        foreach ($appends as [$shard, $bytes]) {
            $segment = $shard === null ? 'main' : 's' . $shard;
            $data = $this->dbPath($name, 'data', $shard);
            clearstatcache();
            if (!isset($files[$segment])) {
                $size = filesize($data);
                $files[$segment] = [$data, $size, ''];
                $lines .= Formats::transactionFileLine($this->txn, $segment, $size, hash('crc32b', (string)file_get_contents($data, false, null, max(0, $size - 256))), 0);
            }
            $files[$segment][2] .= $bytes;
            if (($with['appends'] ?? true) !== false) {
                file_put_contents($data, $bytes, FILE_APPEND);
            }
        }
        $state = $this->lockState($name);
        $generation = json_decode((string)file_get_contents($this->dbPath($name, 'current')), true)['generation'];
        $record = str_pad(rtrim($state['gen'] . ':' . $state['epoch'] . ' ' . ($with['record'] ?? 'm')), 128);
        $header = $with['header'] ?? Formats::transactionHeader($this->txn, $with['epoch'] ?? $state['epoch'], $with['generation'] ?? $generation);
        if (!empty($with['crc'])) {
            $this->assertSame(1, preg_match('/^(T1 [0-9a-f]{32} [0-9a-f]{8} [0-9]+ [0-9a-f]{7})([0-9a-f])( *)$/D', $header, $m));
            $header = $m[1] . ($m[2] === '0' ? '1' : '0') . $m[3];
        }
        file_put_contents($this->dbPath($name, 'lock'), $record . $header . ($with['lines'] ?? $lines) . "\n" . ($with['after'] ?? ''));
        clearstatcache();
        return $files;
    }

    /** sha1 of every file of a database, by its path in the database's directory */
    private function bytesOf(string $name): array
    {
        clearstatcache();
        $home = $this->dbPath($name, 'home');
        $bytes = [];
        foreach ($this->dbFiles($name) as $file) {
            $bytes[$file] = sha1_file($home . $file);
        }
        return $bytes;
    }

    /** The exception code of a call (null: it returned) */
    private function codeOf(callable $call): ?int
    {
        \noneDB::clearStaticCache();
        try {
            $call();
            return null;
        } catch (\RuntimeException $e) {
            return $e->getCode();
        }
    }

    /**
     * @test "m" and an open header of the record's epoch: pending. The next session cuts every file back to the size
     * its line says, keeps what it cut, and goes on; the database is as before the transaction.
     * @dataProvider transactionLayouts
     */
    public function aPendingTransactionInTheLockFileIsUndone(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $segments = $shardOfKey1 === null ? ['main'] : ['s0', 's2'];
        $cases = [
            'the journal of a killed transaction' => [],
            // what a power loss can make of the appended bytes: a size that reached the disk without them
            'the appended bytes are NUL bytes' => ['nul' => true],
            // lines of an earlier, longer transaction stay in the file after the empty line that ends this one
            'lines of an earlier transaction follow' => ['after' => Formats::transactionFileLine($this->txn, $segments[0], 0, '00000000', 0)
                . Formats::transactionDerivedLine($this->txn, 'segments/' . $segments[0] . '.kix')],
            // a transaction over the flag of the write buffer and of the journal: the record keeps them
            'other flags in the record' => ['record' => 'b m'],
        ];
        foreach ($cases as $case => $with) {
            $this->cleanTestDirectory();
            $this->build('pt', $config);
            $before = $this->bytesOf('pt');
            $files = $this->leaveTransaction('pt', $shardOfKey1, $shardOfKey12, $with);
            if (isset($with['nul'])) {
                foreach ($files as $segment => [$data, $size, $bytes]) {
                    $nul = str_repeat("\0", strlen($bytes));
                    file_put_contents($data, substr((string)file_get_contents($data), 0, $size) . $nul);
                    $files[$segment][2] = $nul;
                }
            }
            $this->assertState('pt', $config, "$case " . json_encode($config));
            $log = $this->db()->getRecoveryLog('pt');
            $this->assertSame(['transaction-rolled-back'], array_values(array_intersect(array_column($log, 'action'), ['transaction-rolled-back', 'transaction-completed', 'transaction-abandoned'])), $case);
            $this->assertContains('txn.' . $this->txn, array_column($log, 'id'), $case);
            foreach ($files as $segment => [$data, $size, $bytes]) {
                $kept = 'q.' . $segment . '.' . $size . '.' . strlen($bytes) . '.' . hash('sha256', $bytes) . '.bin';
                $this->assertSame($bytes, (string)@file_get_contents($this->dbPath('pt', 'quarantine') . $kept), "$case: what was cut from $segment is kept");
                $this->assertContains(['txn-undo', $segment . '.jsonl', $kept], array_map(function ($e) {
                    return [$e['action'], $e['file'] ?? null, $e['quarantine'] ?? null];
                }, $log), $case);
            }
            $area = Formats::transactionArea($this->dbPath('pt', 'lock'));
            $this->assertNotContains('m', $area['flags'], $case);
            $this->assertNull($area['header'], $case);
            if ($case === 'the journal of a killed transaction') {
                // nothing but the lock file, the recovery log, the quarantine and the write of assertState() differs
                $this->assertNotSame($this->lockState('pt')['epoch'], '', $case);
                $this->assertArrayHasKey('FORMAT', $before);
            }
        }
    }

    /**
     * @test A line that never got finished stands for a write that never began: the journal ends there. A line
     * that names no file of the journal's kinds ends it too, and can never make the recovery touch another file.
     * @dataProvider transactionLayouts
     */
    public function aJournalEndsAtItsFirstLineThatIsNone(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $first = $shardOfKey1 === null ? 'main' : 's0';
        $tails = [
            'a line cut short' => function (string $line) {
                return substr($line, 0, 20);
            },
            'a line without its end' => function (string $line) {
                return substr($line, 0, -1);
            },
            'a line with another checksum' => function (string $line) {
                return substr($line, 0, -9) . (substr($line, -9, 8) === '00000000' ? '00000001' : '00000000') . "\n";
            },
            'a line of another transaction' => function (string $line) {
                return Formats::transactionFileLine('0123456789abcdef0123456789abcdef', 'main', 0, '00000000', 0);
            },
            'a line that names a data file as derived' => function (string $line) use ($first) {
                return Formats::transactionDerivedLine($this->txn, 'segments/' . $first . '.jsonl');
            },
            'a line that names a file outside the generation' => function (string $line) {
                return Formats::transactionDerivedLine($this->txn, '../../FORMAT');
            },
            'a line of an unknown kind' => function (string $line) {
                $text = substr($this->txn, 0, 8) . ' x main 0';
                return $text . ' ' . hash('crc32b', $text) . "\n";
            },
        ];
        foreach ($tails as $case => $tail) {
            $this->cleanTestDirectory();
            $this->build('pj', $config);
            \noneDB::clearStaticCache();
            // The first file was appended to; the line after it is none, and a good line of a file follows it: the
            // journal has ended before, so that file is never cut to the size the line says (0)
            $data = $this->dbPath('pj', 'data', $shardOfKey1);
            clearstatcache();
            $size = filesize($data);
            $good = Formats::transactionFileLine($this->txn, $first, $size, hash('crc32b', (string)file_get_contents($data, false, null, max(0, $size - 256))), 0);
            $other = $shardOfKey12 === null ? 'main' : 's' . $shardOfKey12;
            $this->leaveTransaction('pj', $shardOfKey1, $shardOfKey12, [
                'appends' => false,
                'lines' => $good . $tail($good) . Formats::transactionFileLine($this->txn, $other === $first ? 'main' : $other, 0, '00000000', 0),
            ]);
            file_put_contents($data, '{"n":1,"c":"TXN","loc":{"type":"Point","coordinates":[1,0.5]},"key":1}' . "\n", FILE_APPEND);
            $this->assertState('pj', $config, "$case " . json_encode($config));
            $this->assertFileExists($this->dbPath('pj', 'format'), $case);
            $this->assertSame(1, count(array_keys(array_column($this->db()->getRecoveryLog('pj'), 'action'), 'txn-undo', true)), "$case: one file was cut");
        }
    }

    /**
     * @test The other states of §4.2.1 are no pending transaction and are never undone: "m" with a header that is
     * not open, not of the record's epoch or not sound is maintenance; an open header without "m" is a transaction
     * that was abandoned, reported and closed by the next journaled write
     * @dataProvider transactionLayouts
     */
    public function whatIsNoPendingTransactionIsNeverUndone(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $open = Formats::transactionHeader($this->txn, '00000000', 1);
        $maintenance = [
            '"m" and a header of spaces' => ['header' => str_repeat(' ', 128)],
            '"m" and a header of NUL bytes' => ['header' => str_repeat("\0", 128)],
            '"m" and a header of another epoch' => ['epoch' => 'ffffffff'],
            '"m" and a header that is no header (a letter after its text)' => ['header' => substr($open, 0, 60) . 'x' . substr($open, 61)],
            '"m" and a header of the record\'s epoch whose checksum does not fit' => ['crc' => true],
            '"m" and a header cut short' => ['header' => substr($open, 0, 40)],
        ];
        foreach ($maintenance as $case => $with) {
            $this->cleanTestDirectory();
            $this->build('pm', $config);
            $this->leaveTransaction('pm', $shardOfKey1, $shardOfKey12, $with);
            $bytes = $this->bytesOf('pm');
            $calls = [
                'find' => function () {
                    $this->db()->find('pm', 0);
                },
                'insert' => function () {
                    $this->db()->insert('pm', ['n' => 1]);
                },
                'bulkWrite' => function () {
                    $this->db()->bulkWrite('pm', [['insert', ['n' => 1]]]);
                },
                'checkIntegrity' => function () {
                    $this->db()->checkIntegrity('pm');
                },
            ];
            foreach ($calls as $call => $run) {
                $this->assertSame(\noneDB::MAINTENANCE_IN_PROGRESS, $this->codeOf($run), "$case: $call");
            }
            $this->assertSame($bytes, $this->bytesOf('pm'), "$case: nothing changed");
        }

        // Abandoned: the lines are data
        $this->cleanTestDirectory();
        $this->build('pm', $config);
        $this->leaveTransaction('pm', $shardOfKey1, $shardOfKey12, ['record' => '']);
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
        ksort($expected);
        $this->assertSame($expected, array_column($db->find('pm', 0), 'c', 'n'), 'abandoned: what the transaction wrote is read');
        $report = $db->checkIntegrity('pm');
        $this->assertSame([false, false, ['id' => $this->txn, 'state' => 'abandoned']], [$report['ok'], $report['pendingRecovery'], $report['transaction']]);
        $this->assertSame([], array_merge($report['badLines'], $report['tornTail'], $report['indexMismatches']), 'abandoned: nothing else is wrong');
        $this->assertFalse($db->getMetrics('pm')['database']['state']['recoveryPending']);
        // a write that is not journaled leaves the header as it is
        $this->assertSame(1, $db->insert('pm', ['n' => 50, 'c' => 'c50', 'loc' => ['type' => 'Point', 'coordinates' => [50, 25]]])['n']);
        $this->assertSame(['id' => $this->txn, 'state' => 'abandoned'], $db->checkIntegrity('pm')['transaction']);
        $this->assertNotContains('transaction-abandoned', array_column($db->getRecoveryLog('pm'), 'action'));
        // the next journaled write logs it and puts its own header in its place
        $this->assertCount(1, $db->bulkWrite('pm', [['update', ['n' => 50], ['set' => ['c' => 'c51']]]])['results']);
        $log = $db->getRecoveryLog('pm');
        $this->assertSame(['transaction-abandoned'], array_values(array_intersect(array_column($log, 'action'), ['transaction-abandoned', 'transaction-rolled-back', 'txn-undo'])));
        $this->assertContains('txn.' . $this->txn, array_column($log, 'id'));
        $report = $db->checkIntegrity('pm');
        $this->assertNull($report['transaction']);
        $this->assertTrue($report['ok'], json_encode($report));
        $expected[50] = 'c51';
        $this->assertSame($expected, array_column($db->find('pm', 0), 'c', 'n'), 'abandoned: never undone');
        $this->assertNull(Formats::transactionArea($this->dbPath('pm', 'lock'))['header']);

        // No "m", and a header that is not open: no transaction at all
        $closed = [
            'a header whose checksum does not fit' => ['crc' => true],
            'a header that is no header' => ['header' => substr($open, 0, 60) . 'x' . substr($open, 61)],
            'a header of NUL bytes' => ['header' => str_repeat("\0", 128)],
        ];
        foreach ($closed as $case => $with) {
            $this->cleanTestDirectory();
            $this->build('pm', $config);
            $this->leaveTransaction('pm', $shardOfKey1, $shardOfKey12, ['record' => '', 'appends' => false] + $with);
            \noneDB::clearStaticCache();
            $report = $this->db($config)->checkIntegrity('pm');
            $this->assertSame([true, null], [$report['ok'], $report['transaction']], $case);
            $this->assertState('pm', $config, $case);
        }
    }

    /**
     * @test A pending transaction that can't be verified stops the database: FORMAT_DAMAGED, and no file is changed. A
     * file shorter than its line says, other bytes before the size the line says, a header of another generation,
     * a state record that is lost while a header is open.
     * @dataProvider transactionLayouts
     */
    public function aTransactionThatCannotBeVerifiedStopsTheDatabase(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $first = $shardOfKey1 === null ? 'main' : 's0';
        $cases = [
            'a file shorter than its line says' => function (array $files) {
                [$data, $size] = reset($files);
                file_put_contents($data, substr((string)file_get_contents($data), 0, $size - 1));
            },
            'other bytes before the size its line says' => function (array $files) {
                [$data, $size] = reset($files);
                $bytes = (string)file_get_contents($data);
                $bytes[$size - 3] = $bytes[$size - 3] === 'x' ? 'y' : 'x';
                file_put_contents($data, $bytes);
            },
            'a header of another generation' => ['generation' => 7],
            'a state record of NUL bytes and an open header' => function () {
                $lock = $this->dbPath('pd', 'lock');
                file_put_contents($lock, str_repeat("\0", 128) . substr((string)file_get_contents($lock), 128));
            },
            'a state record that is no record and an open header' => function () {
                $lock = $this->dbPath('pd', 'lock');
                file_put_contents($lock, str_pad('garbage here', 128) . substr((string)file_get_contents($lock), 128));
            },
        ];
        foreach ($cases as $case => $damage) {
            $this->cleanTestDirectory();
            $this->build('pd', $config);
            $files = $this->leaveTransaction('pd', $shardOfKey1, $shardOfKey12, is_array($damage) ? $damage : []);
            if (!is_array($damage)) {
                $damage($files);
            }
            $bytes = $this->bytesOf('pd');
            $calls = [
                'find' => function () {
                    $this->db()->find('pd', 0);
                },
                'insert' => function () {
                    $this->db()->insert('pd', ['n' => 1]);
                },
                'bulkWrite' => function () {
                    $this->db()->bulkWrite('pd', [['insert', ['n' => 1]]]);
                },
            ];
            foreach ($calls as $call => $run) {
                $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf($run), "$case: $call");
                $this->assertSame($bytes, $this->bytesOf('pd'), "$case: $call changed nothing");
            }
            $this->assertNotEmpty($first);
        }
    }

    /**
     * @test The marker of the transaction's id holds its sealed record (STORAGE_FORMAT.md §7.4): the transaction was
     * committed, for every database of it at once. The pending database is completed, not undone: its lines stay. A
     * marker that no database names in an open header any more is removed.
     * @dataProvider transactionLayouts
     */
    public function aPendingTransactionWhoseMarkerExistsIsCompleted(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $this->txn = $this->txnOf(['pc']); // a committed transaction over them (§7.4)
        foreach (['the record of its transaction'] as $case) {
            $this->cleanTestDirectory();
            $this->build('pc', $config);
            $this->leaveTransaction('pc', $shardOfKey1, $shardOfKey12);
            $marker = $this->markerOf();
            $this->makeCommitMarker(['pc']);
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
            ksort($expected);
            $this->assertSame($expected, array_column($db->find('pc', 0), 'c', 'n'), "$case: what the transaction wrote is there");
            $area = Formats::transactionArea($this->dbPath('pc', 'lock'));
            $this->assertNotContains('m', $area['flags'], $case);
            $this->assertNull($area['header'], $case);
            $log = $db->getRecoveryLog('pc');
            $this->assertSame(['transaction-completed'], array_values(array_intersect(array_column($log, 'action'), ['transaction-completed', 'transaction-rolled-back', 'txn-undo'])), $case);
            $this->assertSame([], glob($this->dbPath('pc', 'quarantine') . 'q.*') ?: [], "$case: nothing was cut");
            clearstatcache();
            $this->assertFileDoesNotExist($marker, "$case: no database names it any more");
            $report = $db->checkIntegrity('pc');
            $this->assertTrue($report['ok'], "$case: " . json_encode($report));
            $this->assertSame(1, $db->insert('pc', ['n' => 100, 'c' => 'new', 'loc' => ['type' => 'Point', 'coordinates' => [1, 1]]])['n'], $case);
            $this->assertSame(14, $db->find('pc', ['c' => 'new'])[0]['key'], $case);
        }
    }
    /**
     * @test The marker commits every database of its transaction (§7.4): each of them, found pending, is completed
     * by its own next session, whenever that comes. So the marker stays while a database still names its id in an
     * open header: the record lists the databases whose lock files are asked. It goes when the last of them is
     * completed.
     * @dataProvider transactionLayouts
     */
    public function aMarkerStaysWhileADatabaseNamesIt(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $this->txn = $this->txnOf(['pa', 'pb']); // a committed transaction over them (§7.4)
        $contents = [
            'a marker that names its databases' => function () {
                return $this->markerRecord($this->txn, ['pa', 'pb']);
            },
        ];
        $marker = $this->testDbDir . '.nonedb-maintenance/txn/' . $this->txn;
        $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
        ksort($expected);
        foreach ($contents as $case => $content) {
            foreach ([['pa', 'pb'], ['pb', 'pa']] as $order) {
                $at = "$case, {$order[0]} first";
                $this->cleanTestDirectory();
                foreach (['pa', 'pb', 'other'] as $name) {
                    $this->build($name, $config);
                }
                $this->leaveTransaction('pa', $shardOfKey1, $shardOfKey12);
                $this->leaveTransaction('pb', $shardOfKey1, $shardOfKey12);
                if (!is_dir(dirname($marker))) {
                    mkdir(dirname($marker), 0750, true);
                }
                file_put_contents($marker, $content());
                \noneDB::clearStaticCache();
                $db = $this->db($config);
                // A database the transaction never wrote to is read: nothing of the transaction moves
                $this->assertSame($this->expected(), array_column($db->find('other', 0), 'c', 'n'), $at);
                clearstatcache();
                $this->assertFileExists($marker, $at);

                $this->assertSame($expected, array_column($db->find($order[0], 0), 'c', 'n'), "$at: what the transaction wrote to {$order[0]} is there");
                clearstatcache();
                $this->assertFileExists($marker, "$at: {$order[1]} still names the marker");
                $area = Formats::transactionArea($this->dbPath($order[1], 'lock'));
                $this->assertSame($this->txn, $area['header']['id'] ?? null, "$at: {$order[1]} is pending still");

                \noneDB::clearStaticCache(); // the second database is completed by another process
                $db = $this->db($config);
                $this->assertSame($expected, array_column($db->find($order[1], 0), 'c', 'n'), "$at: what the transaction wrote to {$order[1]} is there too");
                clearstatcache();
                $this->assertFileDoesNotExist($marker, "$at: no database names it any more");
                foreach ($order as $name) {
                    $log = array_column($db->getRecoveryLog($name), 'action');
                    $this->assertSame(['transaction-completed'], array_values(array_intersect($log, ['transaction-completed', 'transaction-rolled-back', 'txn-undo'])), "$at: $name");
                    $this->assertTrue($db->checkIntegrity($name)['ok'], "$at: $name");
                }
            }
        }
    }

    /**
     * @test §4.2.1: a new lock epoch goes out with the header of a pending transaction, and of nothing else. "m"
     * beside an open header of another epoch is maintenance: a rewrite of the record must not make a pending
     * transaction of it (the next session would cut what its lines name, from data written since). The new epoch is
     * asked for inside a session that passes the mark, as those of a key operation do.
     */
    public function aNewLockEpochNeverMakesAPendingTransactionOfWhatIsNone(): void
    {
        $config = ['shardingEnabled' => false];
        $this->build('nm', $config);
        $this->leaveTransaction('nm', null, null, ['epoch' => '0a0b0c0d']);
        $lock = $this->dbPath('nm', 'lock');
        $before = Formats::transactionArea($lock);
        $this->assertNotSame($before['epoch'], $before['header']['epoch'], 'the state of the test: the header is of another epoch than the record');
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        Testing::set('maintenanceDepth', 1);
        try {
            (function () {
                $this->withLock('nm', true, function () {
                    $this->bumpEpoch('nm');
                });
            })->call(Testing::engine($db));
        } finally {
            Testing::set('maintenanceDepth', 0);
        }
        $after = Formats::transactionArea($lock);
        $this->assertNotSame($before['epoch'], $after['epoch'], 'the record has a new epoch');
        $this->assertContains('m', $after['flags']);
        $this->assertSame($before['header'], $after['header'], 'the header is as it was');
        $this->assertSame(\noneDB::MAINTENANCE_IN_PROGRESS, $this->codeOf(function () use ($config) {
            $this->db($config)->find('nm', 0);
        }), 'and the database reads as it did: under maintenance, nothing undone');
        $this->assertSame($before['lines'], Formats::transactionArea($lock)['lines']);
    }

    /** The ways a lock file can't be read by the process that wants to know whether it names a marker */
    public static function lockFilesThatCannotBeRead(): array
    {
        return [
            // On Windows flock() is a mandatory lock: no other handle reads a file that is locked exclusively. Elsewhere
            // the file reads as it is, pending, and names the marker.
            'another handle holds it exclusively' => ['held'],
            'it cannot be opened' => ['closed'],
            'its bytes cannot be read' => ['short'],
        ];
    }

    /**
     * Make the lock file of $name unreadable in the way $how says; returns what puts things back. "short" cuts the
     * header off when the engine is about to read it (the file was measured before): fewer bytes come than it has,
     * as from a read that fails.
     */
    private function makeLockUnreadable(string $name, string $how): callable
    {
        $lock = $this->dbPath($name, 'lock');
        if ($how === 'held') {
            $held = fopen($lock, 'r+b');
            $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
            return function () use ($held) {
                flock($held, LOCK_UN);
                fclose($held);
            };
        }
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a file an unprivileged process can make unreadable');
        }
        if ($how === 'closed') {
            $this->assertTrue(chmod($lock, 0));
            return function () use ($lock) {
                chmod($lock, 0640);
            };
        }
        $bytes = (string)file_get_contents($lock);
        $cut = 0;
        $this->setFaultHook(function ($point, $context) use ($lock, &$cut) {
            if ($point === 'lock:read' && $context['path'] === $lock) {
                $handle = fopen($lock, 'r+b');
                ftruncate($handle, 128);
                fclose($handle);
                $cut++;
            }
        });
        return function () use ($lock, $bytes, &$cut) {
            $this->setFaultHook(null);
            $this->assertSame(1, $cut, 'the lock file was read, once');
            file_put_contents($lock, $bytes);
        };
    }

    /**
     * @test §7.4 step 6: a lock file that can't be read counts as one that names the marker (it may: nothing says
     * otherwise). The marker stays, and the database behind that lock file is completed by its own next session. A marker taken
     * away on the word of a read that failed would have that database undone while the other keeps the transaction.
     * @dataProvider lockFilesThatCannotBeRead
     */
    public function aMarkerStaysWhileALockFileCannotBeRead(string $how): void
    {
        $this->txn = $this->txnOf(['pa', 'pb']); // a committed transaction over them (§7.4)
        $config = ['shardingEnabled' => false];
        $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
        ksort($expected);
        foreach (['a marker that names its databases'] as $case) {
            $this->cleanTestDirectory();
            $this->build('pa', $config);
            $this->build('pb', $config);
            $this->leaveTransaction('pa', null, null);
            $this->leaveTransaction('pb', null, null);
            $this->makeCommitMarker(['pa', 'pb']);
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $restore = $this->makeLockUnreadable('pa', $how);
            try {
                $this->assertSame($expected, array_column($db->find('pb', 0), 'c', 'n'), "$case: pb is completed");
            } finally {
                $restore();
            }
            clearstatcache();
            $this->assertFileExists($this->markerOf(), "$case: the lock file of pa could not be read: it may name the marker");
            $this->assertNull(Formats::transactionArea($this->dbPath('pb', 'lock'))['header'], $case);

            \noneDB::clearStaticCache(); // pa is completed by another process
            $db = $this->db($config);
            $this->assertSame($expected, array_column($db->find('pa', 0), 'c', 'n'), "$case: pa is completed by its own session, not undone");
            clearstatcache();
            $this->assertFileDoesNotExist($this->markerOf(), "$case: no database names it any more");
            foreach (['pa', 'pb'] as $name) {
                $log = array_column($db->getRecoveryLog($name), 'action');
                $this->assertSame(['transaction-completed'], array_values(array_intersect($log, ['transaction-completed', 'transaction-rolled-back', 'txn-undo'])), "$case: $name");
                $this->assertTrue($db->checkIntegrity($name)['ok'], "$case: $name");
            }
        }
    }

    /**
     * @test §7.4: only the whole record of the transaction commits. A process makes the marker by renaming a temp file
     * that holds the whole record (synced first in durable mode): a marker that holds anything else was never made so
     * (a power loss in performance mode took its bytes, the file was damaged), and a database of the transaction may be
     * completed already. Nothing is decided on it: every session of either database fails with FORMAT_DAMAGED, no file
     * changes, the marker stays. Without a marker the transaction was not committed: both databases are undone, and
     * the temp file of the marker (a process killed before the rename) goes with the first undo.
     * @dataProvider transactionLayouts
     */
    public function aMarkerThatHoldsNoRecordOfItsTransactionDecidesNothing(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $cases = [
            'no marker' => null,
            'an empty marker' => function (string $record) {
                return '';
            },
            'a record cut short' => function (string $record) {
                return substr($record, 0, intdiv(strlen($record), 2));
            },
            'a record without its last newline' => function (string $record) {
                return substr($record, 0, -1);
            },
            'a record whose checksum does not hold' => function (string $record) {
                return str_replace($this->locatorOf('pa'), strrev($this->locatorOf('pa')), $record);
            },
            'a record of another transaction' => function (string $record) {
                return $this->markerRecord('0123456789abcdef0123456789abcdef', ['pa', 'pb']);
            },
            'a record of another kind' => function (string $record) {
                return $this->sealRecord(['magic' => 'NONEDB4', 'kind' => 'store', 'id' => $this->txn, 'databases' => []]);
            },
            'no record' => function (string $record) {
                return "no record\n";
            },
        ];
        foreach ($cases as $case => $content) {
            $this->cleanTestDirectory();
            $this->build('pa', $config);
            $this->build('pb', $config);
            $this->leaveTransaction('pa', $shardOfKey1, $shardOfKey12);
            $this->leaveTransaction('pb', $shardOfKey1, $shardOfKey12);
            $record = $this->markerRecord($this->txn, ['pa', 'pb']);
            $this->makeMarker($this->txn . '.tmp0a1b2c3d', $record); // the whole record, never renamed
            if ($content !== null) {
                $this->makeMarker($this->txn, $content($record));
            }
            \noneDB::clearStaticCache();
            if ($content !== null) {
                $tree = $this->tree();
                foreach (['pb', 'pa'] as $name) {
                    $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () use ($config, $name) {
                        $this->db($config)->find($name, 0);
                    }), "$case: $name");
                }
                $this->assertSame($tree, $this->tree(), "$case: nothing was changed");
                continue;
            }
            $db = $this->db($config);
            $this->assertSame($this->expected(), array_column($db->find('pb', 0), 'c', 'n'), "$case: pb is undone");
            $this->assertSame([], $this->markerFiles(), "$case: the temp file does not outlive the first undo");
            $this->assertSame($this->expected(), array_column($db->find('pa', 0), 'c', 'n'), "$case: pa is undone");
            foreach (['pa', 'pb'] as $name) {
                $actions = array_values(array_intersect(array_column($db->getRecoveryLog($name), 'action'), ['transaction-rolled-back', 'transaction-completed']));
                $this->assertSame(['transaction-rolled-back'], $actions, "$case: $name");
                $area = Formats::transactionArea($this->dbPath($name, 'lock'));
                $this->assertSame([[], null], [$area['flags'], $area['header']], "$case: $name: " . $area['record']);
                $this->assertTrue($db->checkIntegrity($name)['ok'], "$case: $name");
            }
            unset($db);
        }
    }

    /**
     * @test §7.4 step 2: a marker that is there and can't be read decides nothing. The session fails and changes
     * nothing: the database stays pending. The next session that reads the marker completes it, and the other
     * database too.
     */
    public function aMarkerThatCannotBeReadDecidesNothing(): void
    {
        $this->txn = $this->txnOf(['pa', 'pb']); // a committed transaction over them (§7.4)
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a file an unprivileged process can make unreadable');
        }
        $config = ['shardingEnabled' => false];
        $this->build('pa', $config);
        $this->build('pb', $config);
        $this->leaveTransaction('pa', null, null);
        $this->leaveTransaction('pb', null, null);
        $this->makeCommitMarker(['pa', 'pb']);
        $tree = $this->tree();
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertTrue(chmod($this->markerOf(), 0));
        try {
            $db->find('pa', 0);
            $thrown = null;
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            chmod($this->markerOf(), 0640);
        }
        $this->assertNotNull($thrown, 'the session fails');
        $this->assertStringContainsString('marker', $thrown->getMessage());
        $this->assertSame($tree, $this->tree(), 'nothing was changed');
        $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
        ksort($expected);
        foreach (['pa', 'pb'] as $name) {
            $this->assertSame($expected, array_column($db->find($name, 0), 'c', 'n'), "$name is completed");
            $this->assertContains('transaction-completed', array_column($db->getRecoveryLog($name), 'action'), $name);
        }
        $this->assertSame([], $this->markerFiles(), 'no database names the marker any more');
    }

    /**
     * @test §7.4 step 6: the cleanup after a completion reads the marker again to know which databases may still name
     * it; a marker it can't read then stays, whatever it holds. Taken away, the database that still names it would be
     * undone by its next session while the first one keeps the transaction.
     */
    public function aMarkerThatCannotBeReadAfterACompletionStays(): void
    {
        $this->txn = $this->txnOf(['pa', 'pb']); // a committed transaction over them (§7.4)
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a file an unprivileged process can make unreadable');
        }
        $config = ['shardingEnabled' => false];
        $this->build('pa', $config);
        $this->build('pb', $config);
        $this->leaveTransaction('pa', null, null);
        $this->leaveTransaction('pb', null, null);
        $this->makeCommitMarker(['pa', 'pb']);
        \noneDB::clearStaticCache();
        $made = 0;
        $this->setFaultHook(function ($point, $context) use (&$made) {
            if ($point === 'txn-recovery:ended' && ($context['db'] ?? null) === 'pa') {
                $this->assertTrue(chmod($this->markerOf(), 0)); // pa is completed: its End write is done
                $made++;
            }
        });
        $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
        ksort($expected);
        $db = $this->db($config);
        try {
            $this->assertSame($expected, array_column($db->find('pa', 0), 'c', 'n'), 'pa is completed');
        } finally {
            $this->setFaultHook(null);
            chmod($this->markerOf(), 0640);
        }
        $this->assertSame(1, $made, 'the marker was made unreadable once');
        $this->assertSame([$this->txn], $this->markerFiles(), 'the marker stays: it could not be read');
        \noneDB::clearStaticCache(); // pb is completed by another process
        $db = $this->db($config);
        $this->assertSame($expected, array_column($db->find('pb', 0), 'c', 'n'), 'pb is completed too, not undone');
        $this->assertSame([], $this->markerFiles(), 'no database names the marker any more');
    }

    /**
     * @test §7.4 step 2: a marker that holds no record goes with the first undo of a database of its transaction, and
     * the undo of the other database, in another process, may be reading it at that moment. A marker that is gone when
     * it is read is no commit either: the database is undone, and the session does not fail.
     */
    public function aMarkerThatGoesWhileItIsReadCommitsNothing(): void
    {
        $config = ['shardingEnabled' => false];
        $this->build('pa', $config);
        $this->build('pb', $config);
        $this->leaveTransaction('pa', null, null);
        $this->leaveTransaction('pb', null, null);
        $this->makeMarker($this->txn, '');
        \noneDB::clearStaticCache();
        $removed = 0;
        $this->setFaultHook(function ($point, $context) use (&$removed) {
            if ($point === 'txn-recovery:marker' && ($context['db'] ?? null) === 'pb') {
                $this->assertTrue(unlink($this->markerOf())); // the undo of pa, in another process
                $removed++;
            }
        });
        $db = $this->db($config);
        try {
            $this->assertSame($this->expected(), array_column($db->find('pb', 0), 'c', 'n'), 'pb is undone');
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertSame(1, $removed, 'the marker went right before its read');
        $this->assertContains('transaction-rolled-back', array_column($db->getRecoveryLog('pb'), 'action'));
        $this->assertSame($this->expected(), array_column($db->find('pa', 0), 'c', 'n'), 'pa is undone');
        $this->assertSame([], $this->markerFiles());
    }

    /**
     * @test §7.4 step 6: a database the marker's record lists whose directory holds no lock file (a drop killed while it
     * removed the directory) names no transaction: the marker goes once the other databases are completed.
     */
    public function aDatabaseWithoutALockFileDoesNotKeepAMarker(): void
    {
        $config = ['shardingEnabled' => false];
        $this->build('pa', $config);
        $this->build('pb', $config);
        $gone = str_repeat('ab', 16);
        $this->assertTrue(mkdir($this->testDbDir . $gone . '.ndb4'));
        $declared = [$this->locatorOf('pa'), $this->locatorOf('pb'), $gone];
        $this->txn = Formats::transactionId($declared, substr(self::TXN, 0, 16));
        $this->leaveTransaction('pa', null, null);
        $this->leaveTransaction('pb', null, null);
        $this->makeMarker($this->txn, $this->sealMarker($this->txn, $declared, array_merge($this->writtenTo(['pa', 'pb']), [['locator' => $gone, 'databaseId' => 'x']])));
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
        ksort($expected);
        $this->assertSame($expected, array_column($db->find('pb', 0), 'c', 'n'), 'pb is completed');
        $this->assertSame([$this->txn], $this->markerFiles(), 'pa still names the marker');
        $this->assertSame($expected, array_column($db->find('pa', 0), 'c', 'n'), 'pa is completed');
        $this->assertSame([], $this->markerFiles(), 'the directory without a lock file names nothing: the marker goes');
    }

    /**
     * @test §7.4 step 2: the marker's record is checked against what the databases of its transaction hold. Its list of
     * the databases named in transaction() must be the one the id was made of, it must name the database that is
     * settled (with the databaseId of its FORMAT), and every named database whose lock file holds the transaction must
     * be one it names. A record that is sealed and valid and contradicts any of that (here: a record changed by hand,
     * sealed again) decides nothing: every session of either database fails with FORMAT_DAMAGED, no file changes, the
     * marker stays. Taken for a commit, the database it leaves out would be undone once the marker was gone, while the
     * other one kept the transaction.
     * @dataProvider transactionLayouts
     */
    public function aMarkerThatContradictsItsTransactionDecidesNothing(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $this->txn = $this->txnOf(['pa', 'pb']);
        $both = [$this->locatorOf('pa'), $this->locatorOf('pb')];
        $cases = [
            'it leaves out a database it wrote to' => function () use ($both) {
                return $this->sealMarker($this->txn, $both, $this->writtenTo(['pa']));
            },
            'its list of the named databases is not the one of the id' => function () {
                return $this->sealMarker($this->txn, [$this->locatorOf('pa')], $this->writtenTo(['pa']));
            },
            'it has no list of the named databases' => function () {
                return $this->sealRecord(['magic' => 'NONEDB4', 'kind' => 'txn', 'id' => $this->txn, 'databases' => $this->writtenTo(['pa', 'pb'])]);
            },
            'it names a database with another identity' => function () use ($both) {
                $written = $this->writtenTo(['pa', 'pb']);
                $written[0]['databaseId'] = 'another';
                $written[1]['databaseId'] = 'another';
                return $this->sealMarker($this->txn, $both, $written);
            },
            'it names a database the transaction did not name' => function () use ($both) {
                return $this->sealMarker($this->txn, $both, array_merge($this->writtenTo(['pa', 'pb']), [['locator' => str_repeat('cd', 16), 'databaseId' => 'x']]));
            },
        ];
        foreach ($cases as $case => $record) {
            $this->cleanTestDirectory();
            $this->build('pa', $config);
            $this->build('pb', $config);
            $this->leaveTransaction('pa', $shardOfKey1, $shardOfKey12);
            $this->leaveTransaction('pb', $shardOfKey1, $shardOfKey12);
            $this->makeMarker($this->txn, $record());
            $tree = $this->tree();
            foreach (['pa', 'pb', 'pa'] as $name) {
                $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () use ($config, $name) {
                    $this->db($config)->find($name, 0);
                }), "$case: $name");
                $this->assertSame($tree, $this->tree(), "$case: $name: nothing was changed");
            }
            foreach (['pa', 'pb'] as $name) {
                $area = Formats::transactionArea($this->dbPath($name, 'lock'));
                $this->assertSame([['m'], $this->txn], [$area['flags'], $area['header']['id'] ?? null], "$case: $name stays pending");
            }
        }
    }

    /**
     * @test §7.4 step 2: every entry of the record's list of named databases is a locator; no path is made of anything
     * else (here an entry that would leave the store's directory, with an id made of the list as it is). Such a record
     * decides nothing.
     */
    public function aListedNameThatIsNoLocatorDecidesNothing(): void
    {
        $config = ['shardingEnabled' => false];
        $declared = ['../escape', $this->locatorOf('pa'), $this->locatorOf('pb')];
        sort($declared, SORT_STRING);
        $this->txn = Formats::transactionId($declared, substr(self::TXN, 0, 16));
        $this->build('pa', $config);
        $this->build('pb', $config);
        $this->leaveTransaction('pa', null, null);
        $this->leaveTransaction('pb', null, null);
        $this->makeMarker($this->txn, $this->sealMarker($this->txn, $declared, $this->writtenTo(['pa', 'pb'])));
        $tree = $this->tree();
        foreach (['pa', 'pb'] as $name) {
            $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () use ($config, $name) {
                $this->db($config)->find($name, 0);
            }), $name);
        }
        $this->assertSame($tree, $this->tree(), 'nothing was changed');
    }

    /**
     * @test §7.4: a database named in transaction() and only read has no journal of the transaction; the marker does not
     * list it among the databases written to, and it neither stops a decision nor keeps the marker. Nor does one that has
     * no lock file at all (pd: no directory)
     */
    public function aNamedDatabaseThatWasOnlyReadDoesNotKeepAMarker(): void
    {
        $config = ['shardingEnabled' => false];
        $this->txn = $this->txnOf(['pa', 'pb', 'pc', 'pd']);
        foreach (['pa', 'pb', 'pc'] as $name) {
            $this->build($name, $config);
        }
        $this->leaveTransaction('pa', null, null);
        $this->leaveTransaction('pb', null, null);
        $this->makeMarker($this->txn, $this->sealMarker($this->txn, [$this->locatorOf('pa'), $this->locatorOf('pb'), $this->locatorOf('pc'), $this->locatorOf('pd')], $this->writtenTo(['pa', 'pb'])));
        $this->assertDirectoryDoesNotExist($this->testDbDir . $this->locatorOf('pd') . '.ndb4');
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
        ksort($expected);
        $this->assertSame($expected, array_column($db->find('pb', 0), 'c', 'n'), 'pb is completed');
        $this->assertSame([$this->txn], $this->markerFiles(), 'pa still names the marker');
        $this->assertSame($expected, array_column($db->find('pa', 0), 'c', 'n'), 'pa is completed');
        $this->assertSame([], $this->markerFiles(), 'no database holds the transaction any more');
        $this->assertSame($this->expected(), array_column($db->find('pc', 0), 'c', 'n'), 'pc is as it was');
    }

    /**
     * @test §7.4 step 2: a database named in transaction() that the marker does not list as written to may still hold
     * the transaction (that would contradict the marker), so its lock file is read; on Windows no other handle reads one
     * that a process holds exclusively. While it can't be read it is read again after lockRetryDelay, as a lock is
     * waited for: here it can be read again after two waits, and the databases are completed.
     */
    public function aNamedDatabaseWhoseLockFileCannotBeReadForAWhileIsWaitedFor(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a file an unprivileged process can make unreadable');
        }
        $config = ['shardingEnabled' => false, 'lockTimeout' => 30];
        $this->leaveTransactionWithAReadDatabase($config);
        $lock = $this->dbPath('pc', 'lock');
        $this->assertTrue(chmod($lock, 0));
        $waits = 0;
        Testing::set('sleepFn', function () use (&$waits, $lock) {
            if (++$waits === 2) {
                chmod($lock, 0640); // the other process lets go
            }
        });
        try {
            $db = $this->db($config);
            $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
            ksort($expected);
            $this->assertSame($expected, array_column($db->find('pa', 0), 'c', 'n'), 'pa is completed');
        } finally {
            Testing::set('sleepFn', null);
            chmod($lock, 0640);
        }
        $this->assertSame(2, $waits, 'read again after each wait, until it could be read');
        $this->assertSame($expected, array_column($db->find('pb', 0), 'c', 'n'), 'pb is completed');
        $this->assertSame([], $this->markerFiles());
    }

    /**
     * @test §7.4 step 2: a lock file of such a database that can't be read up to lockTimeout (5 s when it is 0: the session
     * holds a lock the holder may wait for) decides nothing: the session fails with LOCK_FAILED, as when a lock can't be
     * taken, a lock timeout is counted, and nothing has been changed. Once it can be read, the databases are completed.
     * @dataProvider unreadableForLong
     */
    public function aNamedDatabaseWhoseLockFileCannotBeReadDecidesNothing(float $lockTimeout, float $waited): void
    {
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a file an unprivileged process can make unreadable');
        }
        $config = ['shardingEnabled' => false, 'lockTimeout' => $lockTimeout];
        $this->leaveTransactionWithAReadDatabase($config);
        $tree = $this->tree();
        $lock = $this->dbPath('pc', 'lock');
        $this->assertTrue(chmod($lock, 0));
        $db = $this->db($config);
        $timeouts = $db->getMetrics()['process']['locks']['timeouts']; // (of the process)
        $started = microtime(true);
        try {
            $db->find('pa', 0);
            $thrown = null;
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            chmod($lock, 0640);
        }
        $this->assertNotNull($thrown, 'the session fails');
        $this->assertSame(\noneDB::LOCK_FAILED, $thrown->getCode(), $thrown->getMessage());
        $elapsed = microtime(true) - $started;
        $this->assertGreaterThanOrEqual($waited, $elapsed, 'after lockTimeout');
        $this->assertLessThan($waited + 3, $elapsed, 'not much longer');
        $this->assertSame($timeouts + 1, $db->getMetrics()['process']['locks']['timeouts'], 'a lock timeout');
        $this->assertSame($tree, $this->tree(), 'nothing was changed');
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
        ksort($expected);
        $this->assertSame($expected, array_column($db->find('pa', 0), 'c', 'n'));
        $this->assertSame($expected, array_column($db->find('pb', 0), 'c', 'n'));
        $this->assertSame([], $this->markerFiles());
    }

    public static function unreadableForLong(): array
    {
        return ['lockTimeout 0.2 s' => [0.2, 0.2], 'lockTimeout 0 (as long as it takes): 5 s' => [0.0, 5.0]];
    }

    /**
     * pa and pb pending under a committed transaction that named pc too and only read it; pc's lock file is longer than
     * its state record (a closed header of spaces: a journaled write was there), so it is read. The marker is in place.
     */
    private function leaveTransactionWithAReadDatabase(array $config): void
    {
        $this->txn = $this->txnOf(['pa', 'pb', 'pc']);
        foreach (['pa', 'pb', 'pc'] as $name) {
            $this->build($name, $config);
        }
        $this->leaveTransaction('pa', null, null);
        $this->leaveTransaction('pb', null, null);
        $lock = $this->dbPath('pc', 'lock');
        file_put_contents($lock, substr((string)file_get_contents($lock), 0, 128) . str_repeat(' ', 128));
        $this->makeMarker($this->txn, $this->sealMarker($this->txn, [$this->locatorOf('pa'), $this->locatorOf('pb'), $this->locatorOf('pc')], $this->writtenTo(['pa', 'pb'])));
        \noneDB::clearStaticCache();
    }

    public static function lockFilesKeyMaintenanceCannotRead(): array
    {
        return ['another handle holds it exclusively' => ['held'], 'it cannot be opened' => ['closed']];
    }

    /**
     * @test §7.4, §9.2: key maintenance settles the transactions of the databases "that no process holds" and then
     * removes the markers no open header names, by the same rule: a lock file it can't read is neither settled nor
     * taken for one that names nothing. Its marker stays, and its database is completed by its own next session.
     * @dataProvider lockFilesKeyMaintenanceCannotRead
     */
    public function keyMaintenanceKeepsAMarkerWhileALockFileCannotBeRead(string $how): void
    {
        $this->txn = $this->txnOf(['pa']); // a committed transaction over them (§7.4)
        $config = ['shardingEnabled' => false];
        $this->build('pa', $config);
        $this->leaveTransaction('pa', null, null);
        $this->makeCommitMarker(['pa']);
        $orphan = Formats::transactionId([], '0123456789abcdef');
        $this->makeMarker($orphan, $this->sealMarker($orphan, [], []));
        \noneDB::clearStaticCache();
        $restore = $this->makeLockUnreadable('pa', $how);
        try {
            $result = \noneDB::registerKey($this->testDbDir, self::SECRET, 'a_new_secret_key_for_these_tests');
        } finally {
            $restore();
        }
        $this->assertSame([true, null], [$result['success'], $result['error'] ?? null], json_encode($result));
        clearstatcache();
        $this->assertFileExists($this->markerOf(), 'the lock file of pa could not be read: it may name the marker');
        $this->assertFileDoesNotExist($this->markerOf($orphan), 'the record of the other marker lists no database: no lock file is asked, it goes');
        $area = Formats::transactionArea($this->dbPath('pa', 'lock'));
        $this->assertSame([['m'], $this->txn], [$area['flags'], $area['header']['id'] ?? null], 'pa was not settled: ' . $area['record']);

        $expected = [1 => 'TXN', 12 => 'TXN2'] + $this->expected();
        ksort($expected);
        $db = $this->db($config);
        $this->assertSame($expected, array_column($db->find('pa', 0), 'c', 'n'), 'pa is completed by its own session, not undone');
        clearstatcache();
        $this->assertFileDoesNotExist($this->markerOf());
        $this->assertTrue($db->checkIntegrity('pa')['ok']);
    }

    // ------------------------------------------------------------------ transactions and key maintenance, backup, restore, drop (§7.4)

    private const OTHER_KEY = 'another_secret_key_for_these_tests';

    /** Directories made outside the test directory */
    private $outside = [];

    protected function tearDown(): void
    {
        foreach ($this->outside as $dir) {
            $this->removeDirectoryTree($dir);
        }
        $this->outside = [];
        parent::tearDown();
    }

    private function outsideDir(string $what): string
    {
        return $this->outside[] = realpath(sys_get_temp_dir()) . "/nonedb_txnstate_{$what}_" . bin2hex(random_bytes(6));
    }

    /** Every file under the test directory: [relative path => sha1] */
    private function tree(): array
    {
        clearstatcache();
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->testDbDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[substr($file->getPathname(), strlen($this->testDbDir))] = sha1_file($file->getPathname());
            }
        }
        ksort($files);
        return $files;
    }

    private function markerOf(?string $id = null): string
    {
        $id = $id ?? $this->txn;
        return $this->testDbDir . '.nonedb-maintenance/txn/' . $id;
    }

    /** A file at the place of the marker of transaction $id, holding $content */
    private function makeMarker(string $id, string $content): void
    {
        if (!is_dir(dirname($this->markerOf($id)))) {
            mkdir(dirname($this->markerOf($id)), 0750, true);
        }
        file_put_contents($this->markerOf($id), $content);
    }

    /** The marker that commits transaction $id over the databases $names of the key $key: its sealed record (§7.4) */
    private function makeCommitMarker(array $names, ?string $id = null, string $key = self::SECRET): void
    {
        $id = $id ?? $this->txn;
        $this->makeMarker($id, $this->markerRecord($id, $names, $key));
    }

    /**
     * The sealed record of the marker of transaction $id over the databases $names of the key $key (§7.4): every one of
     * them named in transaction() (`declared`) and written to (`databases`)
     */
    private function markerRecord(string $id, array $names, string $key = self::SECRET): string
    {
        return $this->sealMarker($id, array_map(function ($name) use ($key) {
            return $this->locatorOf($name, $key);
        }, $names), $this->writtenTo($names, $key));
    }

    /** The marker's entries of the databases $names of the key $key: locator and databaseId (of their FORMAT) */
    private function writtenTo(array $names, string $key = self::SECRET): array
    {
        $databases = [];
        foreach ($names as $name) {
            $format = $this->testDbDir . $this->locatorOf($name, $key) . '.ndb4/FORMAT';
            $databases[] = ['locator' => $this->locatorOf($name, $key), 'databaseId' => json_decode((string)file_get_contents($format), true)['databaseId']];
        }
        return $databases;
    }

    /** A sealed record of the kind txn: the id, the locators named in transaction(), the databases written to */
    private function sealMarker(string $id, array $declared, array $databases): string
    {
        sort($declared, SORT_STRING);
        return $this->sealRecord(['magic' => 'NONEDB4', 'kind' => 'txn', 'id' => $id, 'declared' => $declared, 'databases' => $databases]);
    }

    /** The names of the files in the directory of the markers */
    private function markerFiles(): array
    {
        clearstatcache();
        $dir = dirname($this->markerOf());
        return is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : [];
    }

    /** The states key maintenance, backup, restore and drop find: what is put on disk, and whether the transaction's lines stay */
    private function transactionStates(): array
    {
        return [
            'pending' => [[], false, null],
            'pending, and its marker exists' => [[], true, 'marker'],
            'abandoned' => [['record' => ''], true, null], // no "m": never undone, its lines are data (§4.2.1)
        ];
    }

    /**
     * @test STORAGE_FORMAT.md §7.4, §9.2: key maintenance settles the transactions of its key's databases before it
     * locks the store: a pending one is undone (or completed, when its marker exists), an abandoned one closed and
     * logged. Then it runs as ever.
     * @dataProvider transactionLayouts
     */
    public function keyMaintenanceSettlesTheTransactionsOfItsDatabasesFirst(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $this->txn = $this->txnOf(['km']); // a committed transaction over them (§7.4)
        $new = 'a_new_secret_key_for_these_tests';
        foreach (['migrateKey', 'registerKey'] as $operation) {
            foreach ($this->transactionStates() as $case => [$with, $linesStay, $marker]) {
                $at = "$operation, $case";
                $this->cleanTestDirectory();
                $this->build('km', $config);
                $this->leaveTransaction('km', $shardOfKey1, $shardOfKey12, $with);
                if ($marker !== null) {
                    $this->makeCommitMarker(['km']);
                }
                \noneDB::clearStaticCache();
                $result = $operation === 'migrateKey' ? \noneDB::migrateKey($this->testDbDir, self::SECRET, $new) : \noneDB::registerKey($this->testDbDir, self::SECRET, $new);
                $this->assertTrue($result['success'], "$at: " . json_encode($result));
                $key = $operation === 'migrateKey' ? $new : self::SECRET;
                $area = Formats::transactionArea($this->testDbDir . $this->locatorOf('km', $key) . '.ndb4/LOCK');
                $this->assertSame([[], null], [$area['flags'], $area['header']], "$at: the header is closed, nothing is marked: " . $area['record']);
                clearstatcache();
                $this->assertFileDoesNotExist($this->markerOf(), $at);
                $db = new \noneDB(['secretKey' => $key, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true] + $config);
                $expected = ($linesStay ? [1 => 'TXN', 12 => 'TXN2'] : []) + $this->expected();
                ksort($expected);
                $this->assertSame($expected, array_column($db->find('km', 0), 'c', 'n'), $at);
                $actions = array_values(array_intersect(
                    array_column($db->getRecoveryLog('km'), 'action'),
                    ['transaction-rolled-back', 'transaction-completed', 'transaction-abandoned', 'transaction-discarded']
                ));
                $this->assertSame([$case === 'pending' ? 'transaction-rolled-back' : ($case === 'abandoned' ? 'transaction-abandoned' : 'transaction-completed')], $actions, $at);
                $report = $db->checkIntegrity('km');
                $this->assertSame([true, null], [$report['ok'], $report['transaction']], "$at: " . json_encode($report));
                unset($db);
            }
        }
    }

    /**
     * @test §9.2 step 2: a target whose transaction can't be undone is still open when its lock is held:
     * MAINTENANCE_BUSY, and nothing was written ("m" with a new epoch would turn it into an abandoned one, which
     * is never undone). registerKey() has no target: it goes through and leaves the database as it is.
     * @dataProvider transactionLayouts
     */
    public function aKeyRotationOverATransactionThatCannotBeUndoneIsBusy(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $this->build('kb', $config);
        $this->build('fine', $config);
        $files = $this->leaveTransaction('kb', $shardOfKey1, $shardOfKey12);
        [$data, $size] = reset($files);
        file_put_contents($data, substr((string)file_get_contents($data), 0, $size - 1)); // shorter than its line says
        $before = $this->tree();
        \noneDB::clearStaticCache();
        $result = \noneDB::migrateKey($this->testDbDir, self::SECRET, 'a_new_secret_key_for_these_tests');
        $this->assertSame([false, \noneDB::MAINTENANCE_BUSY], [$result['success'], $result['code']], json_encode($result));
        $this->assertStringContainsString("'kb'", (string)$result['error']);
        $this->assertSame($before, $this->tree(), 'nothing was written');
        $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () {
            $this->db()->find('kb', 0);
        }));
        $this->assertSame($this->expected(), array_column($this->db($config)->find('fine', 0), 'c', 'n'), 'the store is open as before');

        $result = \noneDB::registerKey($this->testDbDir, self::SECRET, 'a_new_secret_key_for_these_tests');
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () {
            $this->db()->find('kb', 0);
        }));
    }

    /**
     * @test §7.4: key maintenance removes the markers no open transaction header names, and leaves one a database
     * still names (here a database of another key, which this maintenance does not open): that database is
     * completed by its own next session, and the marker goes then
     */
    public function keyMaintenanceRemovesTheMarkersNothingNames(): void
    {
        $config = ['shardingEnabled' => false];
        $this->build('mine', $config);
        $other = new \noneDB(['secretKey' => self::OTHER_KEY, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true] + $config);
        $this->assertTrue(\noneDB::registerKey($this->testDbDir, self::SECRET, self::OTHER_KEY)['success']);
        $other->insert('theirs', [['n' => 0], ['n' => 1]]);
        unset($other);
        \noneDB::clearStaticCache();
        // The database of the other key is pending under a transaction that was committed: its marker exists
        $named = Formats::transactionId([$this->locatorOf('theirs', self::OTHER_KEY)], 'aaaaaaaabbbbcccc');
        $lock = $this->testDbDir . $this->locatorOf('theirs', self::OTHER_KEY) . '.ndb4/LOCK';
        $area = Formats::transactionArea($lock);
        file_put_contents($lock, str_pad(substr($area['record'], 0, strpos($area['record'] . ' ', ' ')) . ' m', 128) . Formats::transactionHeader($named, $area['epoch'], 1) . "\n");
        $this->makeCommitMarker(['theirs'], $named, self::OTHER_KEY);
        // ... and four markers nothing names: an empty one and one that is no record (nothing is decided on them: they
        // stay), the record of a transaction over "mine" (it goes), and one whose record contradicts its id (its list of
        // databases is not the one the id was made of: it stays) (§7.4)
        $mine = [$this->locatorOf('mine')];
        $orphans = ['0123456789abcdef0123456789abcdef', Formats::transactionId($mine, 'fedcba9876543210'), '00000000000000000000000000000001',
            Formats::transactionId($mine, '1111111111111111')];
        $this->makeMarker($orphans[0], '');
        $this->makeMarker($orphans[1], $this->sealMarker($orphans[1], $mine, [['locator' => $mine[0], 'databaseId' => 'x']]));
        $this->makeMarker($orphans[2], "no record\n");
        $this->makeMarker($orphans[3], $this->sealMarker($orphans[3], [], [['locator' => $mine[0], 'databaseId' => 'x']]));
        // ... and one whose record leaves out a database of the other key that holds its transaction: it stays too
        $other = new \noneDB(['secretKey' => self::OTHER_KEY, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true] + $config);
        $other->insert('left', [['n' => 0]]);
        unset($other);
        \noneDB::clearStaticCache();
        $leftOut = Formats::transactionId([$this->locatorOf('left', self::OTHER_KEY)], '2222222222222222');
        $lockOfLeft = $this->testDbDir . $this->locatorOf('left', self::OTHER_KEY) . '.ndb4/LOCK';
        $areaOfLeft = Formats::transactionArea($lockOfLeft);
        file_put_contents($lockOfLeft, str_pad(substr($areaOfLeft['record'], 0, strpos($areaOfLeft['record'] . ' ', ' ')) . ' m', 128) . Formats::transactionHeader($leftOut, $areaOfLeft['epoch'], 1) . "\n");
        $this->makeMarker($leftOut, $this->sealMarker($leftOut, [$this->locatorOf('left', self::OTHER_KEY)], []));
        // ... and the temp file of a marker that was never renamed, whose transaction no database names any more
        $this->makeMarker($orphans[0] . '.tmp0a1b2c3d', $this->sealRecord(['magic' => 'NONEDB4', 'kind' => 'txn', 'id' => $orphans[0], 'databases' => []]));
        file_put_contents(dirname($this->markerOf()) . '/note.txt', 'not a marker'); // nothing of the engine's
        $databases = glob($this->testDbDir . '*.ndb4');

        $this->assertTrue(\noneDB::registerKey($this->testDbDir, self::SECRET, 'a_third_secret_key_for_these_tests')['success']);
        clearstatcache();
        // (the database of the other key is not opened under this one: no directory is made for its name)
        $this->assertSame($databases, glob($this->testDbDir . '*.ndb4'), 'the maintenance makes no database');
        $left = array_values(array_diff(scandir(dirname($this->markerOf())), ['.', '..']));
        sort($left);
        $kept = [$named, $orphans[0], $orphans[2], $orphans[3], $leftOut, 'note.txt'];
        sort($kept);
        $this->assertSame($kept, $left, 'the marker of mine and the temp file are gone; the one a database names, and those nothing can be decided on, stay');

        $other = new \noneDB(['secretKey' => self::OTHER_KEY, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true] + $config);
        $this->assertSame([0, 1], array_column($other->find('theirs', 0), 'n'));
        $this->assertContains('transaction-completed', array_column($other->getRecoveryLog('theirs'), 'action'));
        clearstatcache();
        $this->assertFileDoesNotExist($this->markerOf($named), 'its database is completed: nothing names it any more');
    }

    /**
     * @test Key maintenance looks at the lock file of every database of the store for an open transaction header
     * (§7.4, §9.2). A LOCK that is no file (here a directory: a damaged database of another key) names none, and
     * nothing is said about it: the maintenance runs as if that directory held no lock file, and removes the
     * markers nothing names. (Found by SpecOperationsTest::migrateKeyRefusals: reading the directory as a file raised
     * a PHP notice.)
     */
    public function aLockThatIsNoFileNamesNoTransaction(): void
    {
        $config = ['shardingEnabled' => false];
        $this->build('mine', $config);
        $other = new \noneDB(['secretKey' => self::OTHER_KEY, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true] + $config);
        $this->assertTrue(\noneDB::registerKey($this->testDbDir, self::SECRET, self::OTHER_KEY)['success']);
        $other->insert('theirs', [['n' => 0], ['n' => 1]]);
        unset($other);
        \noneDB::clearStaticCache();
        $lock = $this->testDbDir . $this->locatorOf('theirs', self::OTHER_KEY) . '.ndb4/LOCK';
        $this->assertTrue(unlink($lock));
        $this->assertTrue(mkdir($lock));
        $orphan = Formats::transactionId([], '0123456789abcdef');
        $this->makeMarker($orphan, $this->sealMarker($orphan, [], []));
        try {
            $result = \noneDB::registerKey($this->testDbDir, self::SECRET, 'a_third_secret_key_for_these_tests');
            $this->assertSame([true, null], [$result['success'], $result['error'] ?? null], json_encode($result));
            clearstatcache();
            $this->assertFileDoesNotExist($this->markerOf($orphan), 'the marker nothing names is gone');
            $this->assertSame(13, $this->db($config)->count('mine'), 'the databases of the key are served');
        } finally {
            rmdir($lock);
        }
    }

    /**
     * @test OPERATIONS.md §9: a backup is taken of a recovered database (backup() is a session: it undoes or completes
     * first) and holds no trace of a transaction: no lock file, the format as ever. A transaction that can't be
     * undone stops backup() as it stops every session.
     * @dataProvider transactionLayouts
     */
    public function aBackupIsTakenOfTheRecoveredDatabase(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $this->txn = $this->txnOf(['pb']); // a committed transaction over them (§7.4)
        foreach (['pending' => false, 'pending, and its marker exists' => true] as $case => $committed) {
            $this->cleanTestDirectory();
            $this->build('pb', $config);
            $this->leaveTransaction('pb', $shardOfKey1, $shardOfKey12);
            if ($committed) {
                $this->makeCommitMarker(['pb']);
            }
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $dir = $this->outsideDir('backup');
            $expected = ($committed ? [1 => 'TXN', 12 => 'TXN2'] : []) + $this->expected();
            ksort($expected);
            $backup = $db->backup('pb', $dir);
            $this->assertSame(count($expected), $backup['records'], $case);
            $names = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $names[] = $file->getFilename();
            }
            $this->assertNotContains('LOCK', $names, "$case: the lock file is no part of a backup");
            $area = Formats::transactionArea($this->dbPath('pb', 'lock'));
            $this->assertSame([[], null], [$area['flags'], $area['header']], "$case: the database was recovered first");
            $this->assertSame($expected, array_column($db->find('pb', 0), 'c', 'n'), $case);
            // what the backup holds: restored as another database
            $this->assertSame('absent', $db->restore($dir, 'copy', ['force' => true])['target'], $case);
            $this->assertSame($expected, array_column($db->find('copy', 0), 'c', 'n'), "$case: the backup holds the recovered records");
            $this->assertTrue($db->checkIntegrity('copy')['ok'], $case);
        }

        $this->cleanTestDirectory();
        $this->build('pb', $config);
        $files = $this->leaveTransaction('pb', $shardOfKey1, $shardOfKey12);
        [$data, $size] = reset($files);
        file_put_contents($data, substr((string)file_get_contents($data), 0, $size - 1));
        $dir = $this->outsideDir('backup');
        $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () use ($dir, $config) {
            $this->db($config)->backup('pb', $dir);
        }));
        clearstatcache();
        $this->assertSame([], is_dir($dir) ? array_values(array_diff(scandir($dir), ['.', '..'])) : [], 'nothing was copied');
    }

    /**
     * @test STORAGE_FORMAT.md §10.3, OPERATIONS.md §5: restore() is the way out of a transaction that can't be undone,
     * and of a transaction header that is open beside a lost state record. The database is restored as a damaged
     * one (a new generation above every one there, the earlier ones left for checkIntegrity() to report), the
     * transaction is thrown away with the generation it wrote to (`transaction-discarded`), and nothing is left
     * to recover.
     * @dataProvider transactionLayouts
     */
    public function restoreIsTheWayOutOfATransactionThatCannotBeUndone(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $cases = [
            'a file shorter than its line says' => function (array $files) {
                [$data, $size] = reset($files);
                file_put_contents($data, substr((string)file_get_contents($data), 0, $size - 1));
            },
            'other bytes before the size its line says' => function (array $files) {
                [$data, $size] = reset($files);
                $bytes = (string)file_get_contents($data);
                $bytes[$size - 3] = $bytes[$size - 3] === 'x' ? 'y' : 'x';
                file_put_contents($data, $bytes);
            },
            'a state record of NUL bytes and an open header' => function () {
                $lock = $this->dbPath('pr', 'lock');
                file_put_contents($lock, str_repeat("\0", 128) . substr((string)file_get_contents($lock), 128));
            },
        ];
        foreach ($cases as $case => $damage) {
            $this->cleanTestDirectory();
            $db = $this->build('pr', $config);
            $dir = $this->outsideDir('backup');
            $db->backup('pr', $dir);
            $db->insert('pr', ['n' => 50, 'c' => 'after the backup', 'loc' => ['type' => 'Point', 'coordinates' => [1, 1]]]); // key 14
            unset($db);
            $damage($this->leaveTransaction('pr', $shardOfKey1, $shardOfKey12));
            $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () use ($config) {
                $this->db($config)->find('pr', 0);
            }), $case);
            $old = (int)basename(rtrim($this->dbPath('pr', 'gen'), '/'));
            // §10.3 step 4.3: the next key of a damaged database is 1 + the highest key of any complete line of its
            // segment files (the damage may have taken the line of key 14, or the transaction's lines of keys 1 and 12)
            $next = 0;
            foreach (glob($this->dbPath('pr', 'gen') . 'segments/*.jsonl') as $segment) {
                $bytes = (string)file_get_contents($segment);
                foreach (explode("\n", (string)substr($bytes, 0, (int)strrpos($bytes, "\n"))) as $line) {
                    $record = json_decode($line, true);
                    if (is_array($record) && (is_int($record['key'] ?? null) || is_int($record['__nonedb_deleted'] ?? null))) {
                        $next = max($next, ($record['key'] ?? $record['__nonedb_deleted']) + 1);
                    }
                }
            }
            $this->assertContains($next, [14, 15], $case);

            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $result = $db->restore($dir, 'pr');
            $this->assertSame(['damaged', $old + 1, $next], [$result['target'], $result['generation'], $result['nextKey']], "$case: " . json_encode($result));
            $area = Formats::transactionArea($this->dbPath('pr', 'lock'));
            $this->assertSame([[], null], [$area['flags'], $area['header']], "$case: nothing is marked, the header is closed: " . $area['record']);
            $this->assertSame($this->expected(), array_column($db->find('pr', 0), 'c', 'n'), "$case: the records of the backup");
            $log = $db->getRecoveryLog('pr');
            $this->assertContains('txn.' . $this->txn, array_column(array_filter($log, function ($event) {
                return $event['action'] === 'transaction-discarded';
            }), 'id'), "$case: " . json_encode(array_column($log, 'action')));
            $this->assertSame([], array_values(array_intersect(array_column($log, 'action'), ['txn-undo', 'transaction-rolled-back', 'transaction-completed'])), "$case: nothing was cut on a guess");
            $report = $db->checkIntegrity('pr');
            $this->assertSame([null, false], [$report['transaction'], $report['pendingRecovery']], $case);
            $this->assertSame(['generation'], array_values(array_unique(array_column($report['indexMismatches'], 'index'))), "$case: the generation that was replaced is all there is to report: " . json_encode($report['indexMismatches']));
            $this->assertSame([$next], $db->insert('pr', ['n' => 60, 'c' => 'new', 'loc' => ['type' => 'Point', 'coordinates' => [2, 2]]])['keys'], "$case: the keys go on where they were");
            // OPERATIONS.md §6: the directory of the generation that was replaced is removed by hand
            $this->removeDirectoryTree($this->dbPath('pr', 'home') . 'generations/' . $old);
            $this->assertTrue($db->checkIntegrity('pr')['ok'], $case);
            unset($db);
            \noneDB::clearStaticCache();
            $this->assertSame($this->expected() + [60 => 'new'], array_column($this->db($config)->find('pr', 0), 'c', 'n'), "$case: a process that held nothing");
        }
    }

    /**
     * The state "absent, and a transaction in the lock file" (§7.4 step 0): the files of database $name went while a
     * transaction was pending, its directory and its lock file stay; $lost: the state record was lost after that
     * @return string the lock file
     */
    private function leaveAbsentWithATransaction(string $name, ?int $shardOfKey1, ?int $shardOfKey12, bool $lost): string
    {
        $this->leaveTransaction($name, $shardOfKey1, $shardOfKey12);
        $lock = $this->dbPath($name, 'lock');
        if ($lost) {
            file_put_contents($lock, str_repeat("\0", 128) . substr((string)file_get_contents($lock), 128));
        }
        $home = $this->dbPath($name, 'home');
        $this->assertTrue(unlink($home . 'FORMAT') && unlink($home . 'CURRENT'));
        $this->removeDirectoryTree($home . 'generations');
        $this->removeDirectoryTree($home . 'recovery');
        clearstatcache();
        $this->assertSame(['LOCK'], array_values(array_diff(scandir($home), ['.', '..'])), 'the state of the test: an absent database');
        $this->assertNotNull(Formats::transactionArea($lock)['header'], 'the state of the test: an open header');
        return $lock;
    }

    /**
     * @test STORAGE_FORMAT.md §7.4 step 0: an absent database has no transaction. What its lock file still names
     * went with the files: the first session closes the header, under a new lock epoch, and makes nothing in the
     * directory (a recovery log there would make a damaged database of an absent one, §8.3). The database is then
     * what an absent one is: a read finds nothing, a write creates it.
     * @dataProvider transactionLayouts
     */
    public function anAbsentDatabaseHasNoTransaction(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        foreach (['a pending transaction' => false, 'a state record of NUL bytes and an open header' => true] as $case => $lost) {
            foreach (['find', 'insert'] as $first) {
                $this->cleanTestDirectory();
                $this->build('pa', $config);
                \noneDB::clearStaticCache();
                $lock = $this->leaveAbsentWithATransaction('pa', $shardOfKey1, $shardOfKey12, $lost);
                $epoch = $lost ? null : $this->lockState('pa')['epoch'];
                $home = $this->dbPath('pa', 'home');
                $db = $this->db($config);
                $at = "$case, then $first()";
                if ($first === 'find') {
                    $this->assertSame($db->find('nevermade', 0), $db->find('pa', 0), "$at: as a database that never was");
                    clearstatcache();
                    $this->assertSame(['LOCK'], array_values(array_diff(scandir($home), ['.', '..'])), "$at: nothing is made in the directory");
                    $area = Formats::transactionArea($lock);
                    $this->assertSame([[], null], [$area['flags'], $area['header']], "$at: nothing is marked, the header is closed: " . $area['record']);
                    $this->assertNotSame($epoch, $area['epoch'], "$at: a new lock epoch");
                    $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', (string)$area['epoch'], $at);
                }
                $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('pa', ['n' => 60, 'c' => 'new', 'loc' => ['type' => 'Point', 'coordinates' => [2, 2]]]), "$at: a write creates the database");
                $area = Formats::transactionArea($lock);
                $this->assertSame([[], null], [$area['flags'], $area['header']], "$at: " . $area['record']);
                $this->assertSame([60 => 'new'], array_column($db->find('pa', 0), 'c', 'n'), $at);
                $report = $db->checkIntegrity('pa');
                $this->assertSame([true, null, false], [$report['ok'], $report['transaction'], $report['pendingRecovery']], "$at: " . json_encode($report['indexMismatches'] ?? null));
                $this->assertSame([], array_column($db->getRecoveryLog('pa'), 'action'), "$at: nothing was recovered, nothing is logged");
                unset($db);
                \noneDB::clearStaticCache();
                $this->assertSame([60 => 'new'], array_column($this->db($config)->find('pa', 0), 'c', 'n'), "$at: a process that held nothing");
            }
        }
    }

    /**
     * @test STORAGE_FORMAT.md §10.3: an absent database takes the creation path, whatever its lock file holds:
     * generation 1, the keys of the backup. A transaction header that is still open there is closed by the session
     * (§7.4 step 0: nothing is undone, nothing logged), and nothing is left to recover.
     * @dataProvider transactionLayouts
     */
    public function aRestoreToAnAbsentDatabaseClosesTheHeaderItsLockFileStillHolds(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        foreach (['a pending transaction' => false, 'a state record of NUL bytes and an open header' => true] as $case => $lost) {
            $this->cleanTestDirectory();
            $db = $this->build('pa', $config);
            $dir = $this->outsideDir('backup');
            $db->backup('pa', $dir);
            unset($db);
            $lock = $this->leaveAbsentWithATransaction('pa', $shardOfKey1, $shardOfKey12, $lost);

            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $result = $db->restore($dir, 'pa');
            $this->assertSame(['absent', 1], [$result['target'], $result['generation']], "$case: " . json_encode($result));
            $area = Formats::transactionArea($lock);
            $this->assertSame([[], null], [$area['flags'], $area['header']], "$case: nothing is marked, the header is closed: " . $area['record']);
            $this->assertSame($this->expected(), array_column($db->find('pa', 0), 'c', 'n'), "$case: the records of the backup");
            $log = array_column($db->getRecoveryLog('pa'), 'action');
            $this->assertSame([], array_values(array_intersect($log, ['txn-undo', 'transaction-rolled-back', 'transaction-completed', 'transaction-discarded'])), "$case: nothing was undone, nothing of the transaction is logged: " . json_encode($log));
            $report = $db->checkIntegrity('pa');
            $this->assertSame([true, null, false], [$report['ok'], $report['transaction'], $report['pendingRecovery']], "$case: " . json_encode($report['indexMismatches'] ?? null));
            $this->assertSame([14], $db->insert('pa', ['n' => 60, 'c' => 'new', 'loc' => ['type' => 'Point', 'coordinates' => [2, 2]]])['keys'], "$case: the keys go on after the backup's");
            unset($db);
            \noneDB::clearStaticCache();
            $this->assertSame($this->expected() + [60 => 'new'], array_column($this->db($config)->find('pa', 0), 'c', 'n'), "$case: a process that held nothing");
        }
    }

    /**
     * @test §7.4 step 1: a pending transaction whose header names a generation older than CURRENT's (a restore()
     * published another one, and its process died before it closed the header) went with that generation: the
     * next session closes the header under a new lock epoch, cuts nothing and logs `transaction-discarded`.
     * A restore() over an abandoned transaction closes it the same way.
     * @dataProvider transactionLayouts
     */
    public function aTransactionOfAGenerationThatWasReplacedIsDiscarded(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $db = $this->build('pg', $config);
        $dir = $this->outsideDir('backup');
        $db->backup('pg', $dir);
        $this->assertSame('present', $db->restore($dir, 'pg')['target']); // generation 2 (sharded: 3) is the current one
        $generation = (int)basename(rtrim($this->dbPath('pg', 'gen'), '/'));
        unset($db);
        $this->leaveTransaction('pg', $shardOfKey1, $shardOfKey12, ['generation' => $generation - 1, 'appends' => false]);
        $epoch = $this->lockState('pg')['epoch'];
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        // The write that closes the header fails, and the process lives on: nothing is closed, and the session that
        // failed holds the state record the file has (checked as it ends, tests/Support/CacheCoherence.php: the mark
        // it could not take away, under the epoch of the header). The next session closes the header.
        $bytes = (string)file_get_contents($this->dbPath('pg', 'lock'));
        CacheCoherence::take();
        CacheCoherence::enable();
        Testing::set('writeFn', function ($fp, $write, $path) {
            return basename((string)$path) === 'LOCK' && strlen($write) === 256 ? false : fwrite($fp, $write);
        });
        try {
            $db->find('pg', 0);
            $this->fail('the session that has to close the header fails');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('lock file', $e->getMessage());
        } finally {
            Testing::set('writeFn', null);
        }
        clearstatcache();
        $this->assertSame($bytes, (string)file_get_contents($this->dbPath('pg', 'lock')), 'nothing reached the lock file');
        $this->assertSame([], CacheCoherence::take(), 'what the session held when it ended');
        if (!getenv('NONEDB_CACHE_CHECK')) {
            CacheCoherence::disable();
        }
        $this->assertSame($this->expected(), array_column($db->find('pg', 0), 'c', 'n'));
        $area = Formats::transactionArea($this->dbPath('pg', 'lock'));
        $this->assertSame([[], null], [$area['flags'], $area['header']], $area['record']);
        $this->assertNotSame($epoch, $area['epoch'], 'a new lock epoch');
        $log = array_column($db->getRecoveryLog('pg'), 'action');
        $this->assertContains('transaction-discarded', $log);
        $this->assertSame([], array_values(array_intersect($log, ['txn-undo', 'transaction-rolled-back'])));
        $this->assertTrue($db->checkIntegrity('pg')['ok']);

        // an abandoned transaction (no "m") under a restore: closed with the generation it wrote to
        $this->leaveTransaction('pg', $shardOfKey1, $shardOfKey12, ['record' => '']);
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame('abandoned', $db->checkIntegrity('pg')['transaction']['state'] ?? null);
        $this->assertSame('present', $db->restore($dir, 'pg')['target']);
        $area = Formats::transactionArea($this->dbPath('pg', 'lock'));
        $this->assertSame([[], null], [$area['flags'], $area['header']], $area['record']);
        $this->assertSame($this->expected(), array_column($db->find('pg', 0), 'c', 'n'), 'the records of the backup');
        $report = $db->checkIntegrity('pg');
        $this->assertSame([true, null], [$report['ok'], $report['transaction']], json_encode($report));
    }

    /**
     * @test §8.2: dropDB() recovers first, as every session; the state record that ends the drop closes a header
     * that is still open (an abandoned transaction: its lines are gone with the database). A database of that name
     * made afterwards has no transaction.
     * @dataProvider transactionLayouts
     */
    public function aDroppedDatabaseKeepsNoTransactionHeader(array $config, ?int $shardOfKey1, ?int $shardOfKey12): void
    {
        $this->txn = $this->txnOf(['pz']); // a committed transaction over them (§7.4)
        foreach ($this->transactionStates() as $case => [$with, $linesStay, $marker]) {
            $this->cleanTestDirectory();
            $this->build('pz', $config);
            $this->leaveTransaction('pz', $shardOfKey1, $shardOfKey12, $with);
            if ($marker !== null) {
                $this->makeCommitMarker(['pz']);
            }
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $this->assertTrue($db->dropDB('pz')['success'], $case);
            $area = Formats::transactionArea($this->dbPath('pz', 'lock'));
            $this->assertSame([[], null], [$area['flags'], $area['header']], "$case: " . $area['record']);
            clearstatcache();
            $this->assertFileDoesNotExist($this->markerOf(), $case);
            $this->assertSame([], $db->find('pz', 0), $case);
            $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('pz', ['n' => 0, 'c' => 'new']), $case);
            $report = $db->checkIntegrity('pz');
            $this->assertSame([true, null], [$report['ok'], $report['transaction']], "$case: " . json_encode($report));
        }
    }
}
