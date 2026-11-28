<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * A write that is rolled back leaves nothing behind (docs/DURABILITY.md §4): not in the data, and not in what is
 * derived from the data while the write was open. A derived file (a global field index made again, a field index, a
 * key-index checkpoint) written between the write's first append and its rollback describes lines that are cut away
 * again; a counter the write raised describes records that are back.
 *
 * Expected values come from the records the database holds after the rollback: those it held before the write.
 * Each test also checks that the derived file in question really was written inside the rolled-back write (the
 * fault point of every atomic replacement), so that it tests what it says.
 */
class RollbackDerivedFilesTest extends RegressionTestCase
{
    /** @var string[] derived files written while the hook of recordWrittenFiles() was set, by name */
    private $written = [];

    /** @return array<string, array{0: array, 1: ?int}> config, the segment of keys 0 and 1 */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false], null],
            'sharded' => [['shardSize' => 2], 0],
        ];
    }

    /** Six records: 'a' … 'f' (sharded: two per shard) with a field index on v */
    private function indexed(array $config): \noneDB
    {
        $db = $this->db($config);
        $db->insert('t', array_map(function ($v) {
            return ['v' => $v, 'n' => 'x'];
        }, ['a', 'b', 'c', 'd', 'e', 'f']));
        $this->assertSame(!empty($config['shardSize']), $db->getShardInfo('t')['sharded']);
        $this->assertTrue($db->createFieldIndex('t', 'v')['success']);
        $this->assertCount(1, $db->find('t', ['v' => 'a'])); // every index file exists
        return $db;
    }

    /** A derived file is lost (it may be at any time: STORAGE_FORMAT.md §6.5) and no process holds it */
    private function lose(string $path): void
    {
        $this->assertFileExists($path);
        $this->assertTrue(unlink($path));
        \noneDB::clearStaticCache();
    }

    /** Record the derived files written from now on (the fault point before each atomic replacement) */
    private function recordWrittenFiles(): void
    {
        $this->written = [];
        $this->setFaultHook(function (string $point, array $context) {
            if ($point === 'atomic:renaming' && $context['mode'] === 'derived') {
                $this->written[] = basename($context['path']);
            }
        });
    }

    /** The write of most tests: a delete that is applied, then an update the data refuses, so both are undone */
    private function refusedAfterADelete(\noneDB $db, int $key, string $lookedUp): void
    {
        $this->recordWrittenFiles();
        $result = $db->bulkWrite('t', [
            ['delete', ['key' => $key]],
            ['update', ['v' => $lookedUp], ['inc' => ['n' => 1]]], // finds its record through the indexes, then is refused
        ]);
        $this->setFaultHook(null);
        $this->assertSame(1, $result['op'] ?? null, json_encode($result));
        $this->assertStringContainsString('is not a number', $result['error'] ?? '');
        $this->assertSame([], $result['results']);
    }

    /** What the database must answer after the rollback: as before the write */
    private function assertAsBefore(\noneDB $db, string $what): void
    {
        $this->assertSame(6, $db->count('t'), "$what: count");
        foreach (['a' => 0, 'b' => 1, 'c' => 2, 'd' => 3, 'e' => 4, 'f' => 5] as $value => $key) {
            $this->assertSame([['v' => $value, 'n' => 'x', 'key' => $key]], $db->find('t', ['v' => $value]), "$what: find v=$value");
            $this->assertSame([['v' => $value, 'n' => 'x', 'key' => $key]], $db->find('t', ['key' => $key]), "$what: find key $key");
            $this->assertSame(1, $db->query('t')->where(['v' => $value])->count(), "$what: builder count v=$value");
        }
        $this->assertTrue($db->checkIntegrity('t')['ok'], "$what: integrity");
    }

    /**
     * @test
     * The global field index is made again inside the write, after the delete took 'a' out of shard 0: it must not
     * say afterwards that shard 0 holds no 'a'
     */
    public function aGlobalFieldIndexMadeInsideARolledBackWriteDoesNotHideARecord(): void
    {
        $this->indexed(['shardSize' => 2]);
        $this->lose($this->dbPath('t', 'gfx', 'v'));
        $db = $this->db(['shardSize' => 2]);
        $this->refusedAfterADelete($db, 0, 'c');
        $this->assertContains('v.gfx', $this->written, 'the global index was made inside the write');
        $this->assertAsBefore($db, 'same process');
        \noneDB::clearStaticCache();
        $this->assertAsBefore($this->db(['shardSize' => 2]), 'another process');
    }

    /**
     * @test
     * The same with a unique rule: the value of the record that is back must still be refused
     */
    public function aUniqueRuleStillHoldsAfterARolledBackWrite(): void
    {
        $db = $this->indexed(['shardSize' => 2]);
        $this->assertSame(['ok' => true], $db->setRules('t', ['unique' => ['v']]));
        $this->lose($this->dbPath('t', 'gfx', 'v'));
        $db = $this->db(['shardSize' => 2]);
        $this->refusedAfterADelete($db, 0, 'c');
        $this->assertContains('v.gfx', $this->written);
        $refused = $db->insert('t', ['v' => 'a', 'n' => 'x']);
        $this->assertSame(0, $refused['n'], json_encode($refused));
        $this->assertStringContainsString('unique', $refused['error'] ?? '');
        $this->assertAsBefore($db, 'same process');
        \noneDB::clearStaticCache();
        $db = $this->db(['shardSize' => 2]);
        $refused = $db->insert('t', ['v' => 'a', 'n' => 'x']);
        $this->assertSame(0, $refused['n'], json_encode($refused));
        $this->assertAsBefore($db, 'another process');
    }

    /**
     * @test
     * A field index built inside a rolled-back write covers the lines of that write. A later write that ends in the
     * same bytes (the same last record line, 256 bytes or more) and has the same length makes the data file look as
     * it did (docs/STORAGE_FORMAT.md §6.5: size and the checksum of the last 256 bytes), but an earlier line holds
     * another value: the index of the rolled-back write must not answer for it.
     * @dataProvider layouts
     */
    public function aFieldIndexOfARolledBackWriteDoesNotFitALaterWriteWithTheSameEnd(array $config, ?int $shard): void
    {
        $this->indexed($config);
        $this->lose($this->dbPath('t', 'fx', 'v', $shard));
        $db = $this->db($config);
        $long = str_repeat('p', 300);
        $size = filesize($this->dbPath('t', 'data', $shard));

        $this->recordWrittenFiles();
        $result = $db->bulkWrite('t', [
            ['update', ['key' => 0], ['set' => ['v' => 'x']]],
            ['update', ['key' => 1], ['set' => ['p' => $long]]],
            ['update', ['v' => 'b'], ['inc' => ['n' => 1]]], // looks 'b' up: the field index is built here; then refused
        ]);
        $this->setFaultHook(null);
        $this->assertSame(2, $result['op'] ?? null, json_encode($result));
        $this->assertContains(basename($this->dbPath('t', 'fx', 'v', $shard)), $this->written, 'the field index was built inside the write');
        $this->assertSame($size, filesize($this->dbPath('t', 'data', $shard)), 'the rollback cut the lines');
        // No lookup through the index here: it would build the index again, and nothing would be left to test

        $this->assertSame(['results' => [['n' => 1], ['n' => 1]]], $db->bulkWrite('t', [
            ['update', ['key' => 0], ['set' => ['v' => 'y']]],      // as long as the line of 'x'
            ['update', ['key' => 1], ['set' => ['p' => $long]]],    // the same line as in the rolled-back write
        ]));
        foreach ([null, 'another process'] as $fresh) {
            if ($fresh !== null) {
                \noneDB::clearStaticCache();
                $db = $this->db($config);
            }
            $this->assertSame([['v' => 'y', 'n' => 'x', 'key' => 0]], $db->find('t', ['v' => 'y']), (string)$fresh);
            $this->assertSame([], $db->find('t', ['v' => 'x']), (string)$fresh);
            $this->assertSame([], $db->find('t', ['v' => 'a']), (string)$fresh);
            $this->assertSame(1, $db->query('t')->where(['v' => 'y'])->count(), (string)$fresh);
            $this->assertTrue($db->checkIntegrity('t')['ok'], (string)$fresh);
        }
    }

    /**
     * @test
     * The same for a key-index checkpoint. A segment whose checkpoint is lost gets a new one when a field index of
     * it is built: inside the write here, covering its lines. After the rollback another process, which holds the
     * segment's key index from before, writes lines of the same length and the same end (another key in the earlier
     * line) and dies before it writes a checkpoint of its own. The checkpoint of the rolled-back write would fit
     * those bytes and point that key at its old line: each key must be read from its own newest line.
     * (A writer that lives writes its checkpoint, a process that loads the index finds the old checkpoint too long,
     * and a sharded database recounts its shards after a rollback: only this sequence, in the single layout, leaves
     * the checkpoint of the rolled-back write in place when the bytes are there again.)
     */
    public function aCheckpointOfARolledBackWriteDoesNotFitALaterWriteWithTheSameEnd(): void
    {
        if (!function_exists('proc_open') || !function_exists('posix_kill')) {
            $this->markTestSkipped('needs proc_open and POSIX signals');
        }
        $config = ['shardingEnabled' => false];
        $this->indexed($config);
        \noneDB::clearStaticCache();
        $this->assertTrue(unlink($this->dbPath('t', 'kix')));
        $this->assertTrue(unlink($this->dbPath('t', 'fx', 'v')));
        $long = str_repeat('p', 300);
        $size = filesize($this->dbPath('t', 'data'));

        // The other process: it reads the segment (and holds its key index), waits, then writes and is killed at its commit
        $signal = sys_get_temp_dir() . '/nonedb_rollback_' . bin2hex(random_bytes(6));
        $child = proc_open([PHP_BINARY, $this->childScript('
            $db = ' . $this->childDb($config) . ';
            if ($db->find("t", ["key" => 0]) !== [["v" => "a", "n" => "x", "key" => 0]]) { echo "unexpected record"; exit(1); }
            touch($argv[1] . ".loaded");
            for ($i = 0; !is_file($argv[1] . ".go"); $i++) { if ($i > 3000) { echo "no signal"; exit(1); } usleep(10000); }
            noneDB\Tests\Support\Testing::setFaultHook(function ($point) { if ($point === "scope:commit") { posix_kill(getmypid(), 9); } });
            $db->bulkWrite("t", [
                ["update", ["key" => 2], ["set" => ["n" => "y"]]],                      // as long as the line of key 0 was, at its place
                ["update", ["key" => 1], ["set" => ["p" => str_repeat("p", 300)]]],     // the same line as in the rolled-back write
            ]);
            echo "not killed";
        '), $signal], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        try {
            for ($i = 0; !is_file($signal . '.loaded'); $i++) {
                $this->assertLessThan(3000, $i, 'the other process reads the segment');
                usleep(10000);
            }
            $db = $this->db($config);
            $this->recordWrittenFiles();
            $result = $db->bulkWrite('t', [
                ['update', ['key' => 0], ['set' => ['n' => 'y']]],
                ['update', ['key' => 1], ['set' => ['p' => $long]]],
                ['update', ['v' => 'b'], ['inc' => ['n' => 1]]], // the field index is built, and with it the segment's checkpoint
            ]);
            $this->setFaultHook(null);
            $this->assertSame(2, $result['op'] ?? null, json_encode($result));
            $this->assertContains('main.kix', $this->written, 'the checkpoint was written inside the write');
            $this->assertSame($size, filesize($this->dbPath('t', 'data')), 'the rollback cut the lines');
            \noneDB::clearStaticCache(); // this process holds nothing of the database from here on
            touch($signal . '.go');
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($child);
            @unlink($signal . '.loaded');
            @unlink($signal . '.go');
        }
        $this->assertSame('', $output, 'the other process was killed at its commit');
        clearstatcache();
        $this->assertGreaterThan($size + 300, filesize($this->dbPath('t', 'data')), 'its lines are there');

        $db = $this->db($config);
        // Key 2 first: its old line is a line of key 2 too, so nothing but the index says which one counts
        $this->assertSame([['v' => 'c', 'n' => 'y', 'key' => 2]], $db->find('t', ['key' => 2]));
        $this->assertSame([['v' => 'a', 'n' => 'x', 'key' => 0]], $db->find('t', ['key' => 0]));
        $this->assertSame($long, $db->find('t', ['key' => 1])[0]['p']);
        $this->assertSame([['v' => 'c', 'n' => 'y', 'key' => 2]], $db->find('t', ['v' => 'c']));
        $this->assertSame(['x', 'x', 'y', 'x', 'x', 'x'], array_column($db->find('t', ['key' => [0, 1, 2, 3, 4, 5]]), 'n'));
        $this->assertSame(6, $db->count('t'));
        $this->assertTrue($db->checkIntegrity('t')['ok']);
    }

    /**
     * @test
     * A derived file written before the write's first append to its segment describes committed lines only: it is
     * kept (a rollback must not cost an index that is right)
     */
    public function anIndexBuiltBeforeTheWritesFirstAppendToItsSegmentIsKept(): void
    {
        $this->indexed(['shardSize' => 2]);
        $path = $this->dbPath('t', 'fx', 'v', 1);
        $this->lose($path);
        $db = $this->db(['shardSize' => 2]);
        $this->recordWrittenFiles();
        $result = $db->bulkWrite('t', [
            ['delete', ['key' => 0]],                           // an append to shard 0
            ['update', ['v' => 'c'], ['inc' => ['n' => 1]]],    // the field index of shard 1 is built, then the update is refused
        ]);
        $this->setFaultHook(null);
        $this->assertSame(1, $result['op'] ?? null, json_encode($result));
        $this->assertContains('s1.v.fx', $this->written);
        $this->assertFileExists($path, 'shard 1 was not written by the rolled-back write: its index describes its data');
        $this->assertAsBefore($db, 'same process');
    }

    /**
     * @test
     * A write that is refused before it appends anything has nothing to undo: the index it built for its lookup
     * describes the data as it is and stays (a refusal must not cost the next write an index build)
     */
    public function anIndexBuiltByAWriteThatAppendsNothingIsKept(): void
    {
        $this->indexed(['shardSize' => 2]);
        $path = $this->dbPath('t', 'fx', 'v', 0);
        $global = $this->dbPath('t', 'gfx', 'v');
        $this->lose($path);
        $this->lose($global);
        $db = $this->db(['shardSize' => 2]);
        $this->recordWrittenFiles();
        $refused = $db->update('t', [['v' => 'a'], ['inc' => ['n' => 1]]]); // found through the indexes, then refused
        $this->setFaultHook(null);
        $this->assertSame(0, $refused['n'], json_encode($refused));
        $this->assertStringContainsString('is not a number', $refused['error'] ?? '');
        $this->assertContains('s0.v.fx', $this->written, 'the field index was built inside the write');
        $this->assertContains('v.gfx', $this->written, 'the global index was made inside the write');
        $this->assertFileExists($path);
        $this->assertFileExists($global);
        $this->assertSame(['sa' => 0, 'sb' => 1], Formats::readFieldIndexFile($path)[1]);
        $this->assertAsBefore($db, 'same process');
    }

    /**
     * A write of two shards that fails at the second, after a lookup from inside it (as the jsonSerialize() of a
     * value that is being written may make one) has made the lost global index again behind its first append: a
     * write without a journal, whose rollback alone undoes it
     * @return \RuntimeException|null what the write threw
     */
    private function failedUpdateWithALookupInside(\noneDB $db, string $indexes): ?\RuntimeException
    {
        $appends = 0;
        $this->written = [];
        $this->setFaultHook(function (string $point, array $context) use ($db, $indexes, &$appends) {
            if ($point === 'atomic:renaming' && $context['mode'] === 'derived') {
                $this->written[] = basename($context['path']);
            }
            if ($point === 'append:after' && ++$appends === 1) {
                $db->find('t', ['v' => 'c']);
            } elseif ($point === 'append:after') {
                throw new \RuntimeException('the second shard cannot be written');
            }
            if ($point === 'rollback:derived') {
                chmod($indexes, 0555); // from now on no file of the directory can be removed
            }
        });
        try {
            $db->update('t', [['key' => [0, 2]], ['set' => ['n' => 'y']]]);
            return null;
        } catch (\RuntimeException $e) {
            return $e;
        } finally {
            $this->setFaultHook(null);
        }
    }

    /**
     * @test
     * A rollback that can't remove what the write derived is not a rollback (DURABILITY.md §2: unknown): the next
     * session recovers the whole database, and what it finds afterwards is what the data holds
     */
    public function aDerivedFileTheRollbackCannotRemoveIsDroppedByTheRecovery(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a directory an unprivileged process can make read-only');
        }
        $this->indexed(['shardSize' => 2]);
        $this->lose($this->dbPath('t', 'gfx', 'v'));
        $db = $this->db(['shardSize' => 2]);
        $indexes = dirname($this->dbPath('t', 'gfx', 'v'));
        try {
            $thrown = $this->failedUpdateWithALookupInside($db, $indexes);
        } finally {
            chmod($indexes, 0755);
        }
        $this->assertNotNull($thrown, 'the rollback could not finish');
        $this->assertSame(\noneDB::OUTCOME_UNKNOWN, $thrown->getCode(), $thrown->getMessage());
        $this->assertContains('v.gfx', $this->written, 'the global index was made inside the write');
        $this->assertFileExists($this->dbPath('t', 'gfx', 'v'), 'the file of the rolled-back write is still there');
        $this->assertContains('J', $this->lockState('t')['flags']);
        $this->assertSame('unknown', $db->getDurability()['lastOperation']['outcome']);
        // The data lines were cut: the database holds what it held before, and every lookup must say so
        $this->assertAsBefore($db, 'same process');
        \noneDB::clearStaticCache();
        $this->assertAsBefore($this->db(['shardSize' => 2]), 'another process');
    }

    /**
     * @test
     * A bulkWrite() has a journal (STORAGE_FORMAT.md §4.2.1): what its undo can't remove stays named there. The
     * caller gets the refusal that caused the undo, the report says rolled back with a recovery pending
     * (DURABILITY.md §2, §3.1), and the next session removes the file before it answers anything.
     */
    public function aDerivedFileTheUndoOfABulkWriteCannotRemoveIsRemovedByTheNextSession(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a directory an unprivileged process can make read-only');
        }
        $this->indexed(['shardSize' => 2]);
        $this->lose($this->dbPath('t', 'gfx', 'v'));
        $db = $this->db(['shardSize' => 2]);
        $indexes = dirname($this->dbPath('t', 'gfx', 'v'));
        $this->written = [];
        $this->setFaultHook(function (string $point, array $context) use ($indexes) {
            if ($point === 'atomic:renaming' && $context['mode'] === 'derived') {
                $this->written[] = basename($context['path']);
            }
            if ($point === 'rollback:derived') {
                chmod($indexes, 0555); // from now on no file of the directory can be removed
            }
        });
        try {
            $result = $db->bulkWrite('t', [['delete', ['key' => 0]], ['update', ['v' => 'c'], ['inc' => ['n' => 1]]]]);
        } finally {
            chmod($indexes, 0755);
            $this->setFaultHook(null);
        }
        $this->assertSame([1, []], [$result['op'] ?? null, $result['results'] ?? null], 'the refusal that caused the undo: ' . json_encode($result));
        $this->assertContains('v.gfx', $this->written, 'the global index was made inside the write');
        $this->assertFileExists($this->dbPath('t', 'gfx', 'v'), 'the undo could not remove it');
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['bulkWrite', 'rolled_back', true], [$last['op'], $last['outcome'], $last['pendingRecovery'] ?? null]);
        $flags = $this->lockState('t')['flags'];
        $this->assertContains('m', $flags, 'the journal stays open');
        $this->assertNotContains('J', $flags);
        // The next session finishes the undo: the database holds what it held before, and every lookup says so
        $this->assertAsBefore($db, 'same process');
        $this->assertNotContains('m', $this->lockState('t')['flags']);
        \noneDB::clearStaticCache();
        $this->assertAsBefore($this->db(['shardSize' => 2]), 'another process');
    }

    /**
     * @test
     * The recovery removes the global indexes because nothing else tells a wrong one from a right one (they are used
     * on the word of their lock epoch). While it can't remove one, the database is not recovered: a session gets an
     * error, never an answer the index decides. Once the file can be removed, the recovery finishes.
     */
    public function aRecoveryThatCannotRemoveAGlobalIndexDoesNotOpenTheDatabase(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a directory an unprivileged process can make read-only');
        }
        // A write without a journal leaves "J" (the full recovery of §7.3), a bulkWrite() its journal ("m", §7.4):
        // either way the file is named for removal, and nothing is answered while it is there
        foreach (['J' => 'an update() that fails', 'm' => 'a bulkWrite() that is refused'] as $flag => $write) {
            $this->cleanTestDirectory();
            $this->indexed(['shardSize' => 2]);
            $this->lose($this->dbPath('t', 'gfx', 'v'));
            $db = $this->db(['shardSize' => 2]);
            $indexes = dirname($this->dbPath('t', 'gfx', 'v'));
            $answers = [];
            try {
                if ($flag === 'J') {
                    $thrown = $this->failedUpdateWithALookupInside($db, $indexes);
                    $this->assertNotNull($thrown, 'the rollback could not finish');
                    $this->assertSame(\noneDB::OUTCOME_UNKNOWN, $thrown->getCode(), $thrown->getMessage());
                } else {
                    $this->setFaultHook(function (string $point) use ($indexes) {
                        if ($point === 'rollback:derived') {
                            chmod($indexes, 0555); // from now on no file of the directory can be removed
                        }
                    });
                    $result = $db->bulkWrite('t', [['delete', ['key' => 0]], ['update', ['v' => 'c'], ['inc' => ['n' => 1]]]]);
                    $this->assertSame(1, $result['op'] ?? null, json_encode($result));
                    $this->assertTrue($db->getDurability()['lastOperation']['pendingRecovery'] ?? null, 'the undo could not finish');
                }
                $this->setFaultHook(null);
                $this->assertContains($flag, $this->lockState('t')['flags'], $write);
                $this->assertFileExists($this->dbPath('t', 'gfx', 'v'), $write);
                // The directory is still read-only: neither this process nor another one gets an answer
                foreach (['this process' => $db, 'another process' => null] as $who => $instance) {
                    if ($instance === null) {
                        \noneDB::clearStaticCache();
                        $instance = $this->db(['shardSize' => 2]);
                    }
                    foreach ([['find', ['t', ['v' => 'a']]], ['count', ['t']], ['insert', ['t', ['v' => 'z', 'n' => 'x']]]] as [$method, $arguments]) {
                        try {
                            $answers[] = "$who, $method: " . json_encode($instance->$method(...$arguments));
                        } catch (\RuntimeException $e) {
                            $this->assertStringContainsString('v.gfx', $e->getMessage(), "$write: $who, $method");
                        }
                    }
                    $this->assertContains($flag, $this->lockState('t')['flags'], "$write: $who");
                }
            } finally {
                chmod($indexes, 0755);
                $this->setFaultHook(null);
            }
            $this->assertSame([], $answers, "$write: no answer from a database that could not be recovered");
            $db = $this->db(['shardSize' => 2]);
            $this->assertAsBefore($db, "$write: once the file can be removed");
            $this->assertSame([], $this->lockState('t')['flags'], $write);
        }
    }

    /**
     * @test
     * A field index the undo of a bulkWrite() could not remove covers lines that are gone. The next session removes
     * it by the journal that names it: a later write of the same length and the same end must not make it fit again
     * (as in aFieldIndexOfARolledBackWriteDoesNotFitALaterWriteWithTheSameEnd).
     * @dataProvider layouts
     */
    public function aFieldIndexTheRollbackCouldNotRemoveNeverFitsAgain(array $config, ?int $shard): void
    {
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a directory an unprivileged process can make read-only');
        }
        $this->indexed($config);
        $path = $this->dbPath('t', 'fx', 'v', $shard);
        $this->lose($path);
        $db = $this->db($config);
        $long = str_repeat('p', 300);
        $size = filesize($this->dbPath('t', 'data', $shard));
        $indexes = dirname($path);
        $this->written = [];
        $this->setFaultHook(function (string $point, array $context) use ($indexes) {
            if ($point === 'atomic:renaming' && $context['mode'] === 'derived') {
                $this->written[] = basename($context['path']);
            }
            if ($point === 'rollback:derived') {
                chmod($indexes, 0555);
            }
        });
        try {
            $result = $db->bulkWrite('t', [
                ['update', ['key' => 0], ['set' => ['v' => 'x']]],
                ['update', ['key' => 1], ['set' => ['p' => $long]]],
                ['update', ['v' => 'b'], ['inc' => ['n' => 1]]], // the field index is built here; then the update is refused
            ]);
        } finally {
            chmod($indexes, 0755);
            $this->setFaultHook(null);
        }
        $this->assertSame(2, $result['op'] ?? null, json_encode($result));
        $this->assertTrue($db->getDurability()['lastOperation']['pendingRecovery'] ?? null, 'the undo could not finish');
        $this->assertContains(basename($path), $this->written, 'the field index was built inside the write');
        $this->assertFileExists($path, 'and the undo could not remove it');
        clearstatcache();
        $this->assertSame($size, filesize($this->dbPath('t', 'data', $shard)), 'the undo cut the lines');
        // No lookup through the index here: the next session is the write (it finishes the undo first)

        $this->assertSame(['results' => [['n' => 1], ['n' => 1]]], $db->bulkWrite('t', [
            ['update', ['key' => 0], ['set' => ['v' => 'y']]],      // as long as the line of 'x'
            ['update', ['key' => 1], ['set' => ['p' => $long]]],    // the same line as in the rolled-back write
        ]));
        foreach ([null, 'another process'] as $fresh) {
            if ($fresh !== null) {
                \noneDB::clearStaticCache();
                $db = $this->db($config);
            }
            $this->assertSame([['v' => 'y', 'n' => 'x', 'key' => 0]], $db->find('t', ['v' => 'y']), (string)$fresh);
            $this->assertSame([], $db->find('t', ['v' => 'x']), (string)$fresh);
            $this->assertSame([], $db->find('t', ['v' => 'a']), (string)$fresh);
            $this->assertSame(1, $db->query('t')->where(['v' => 'y'])->count(), (string)$fresh);
            $this->assertTrue($db->checkIntegrity('t')['ok'], (string)$fresh);
        }
    }

    /**
     * @test
     * The same for a checkpoint the undo of a bulkWrite() could not remove, when the process that recovers the
     * database holds the segment's key index already (it reads no checkpoint then): the recovery removes the
     * checkpoint all the same.
     * The process writes lines of the same length and the same end and dies before it writes a checkpoint of its
     * own, as in aCheckpointOfARolledBackWriteDoesNotFitALaterWriteWithTheSameEnd.
     */
    public function aCheckpointTheRollbackCouldNotRemoveNeverFitsAgain(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open') || !function_exists('posix_kill') || posix_geteuid() === 0) {
            $this->markTestSkipped('needs proc_open, POSIX signals and a directory an unprivileged process can make read-only');
        }
        $config = ['shardingEnabled' => false];
        $this->indexed($config);
        \noneDB::clearStaticCache();
        $this->assertTrue(unlink($this->dbPath('t', 'kix')));
        $this->assertTrue(unlink($this->dbPath('t', 'fx', 'v')));
        $long = str_repeat('p', 300);
        $size = filesize($this->dbPath('t', 'data'));
        $segments = dirname($this->dbPath('t', 'data'));

        $signal = sys_get_temp_dir() . '/nonedb_rollback_' . bin2hex(random_bytes(6));
        $child = proc_open([PHP_BINARY, $this->childScript('
            $db = ' . $this->childDb($config) . ';
            if ($db->find("t", ["key" => 0]) !== [["v" => "a", "n" => "x", "key" => 0]]) { echo "unexpected record"; exit(1); }
            touch($argv[1] . ".loaded");
            for ($i = 0; !is_file($argv[1] . ".go"); $i++) { if ($i > 3000) { echo "no signal"; exit(1); } usleep(10000); }
            // Killed at the commit of the write: the first commit after a line was appended to the data file
            // (the session recovers the database first, in a scope of its own)
            noneDB\Tests\Support\Testing::setFaultHook(function ($point, $context) {
                static $appended = false;
                if ($point === "append:after" && substr($context["path"], -6) === ".jsonl" && basename(dirname($context["path"])) === "segments") { $appended = true; }
                if ($point === "scope:commit" && $appended) { posix_kill(getmypid(), 9); }
            });
            $db->bulkWrite("t", [
                ["update", ["key" => 2], ["set" => ["n" => "y"]]],                      // as long as the line of key 0 was, at its place
                ["update", ["key" => 1], ["set" => ["p" => str_repeat("p", 300)]]],     // the same line as in the rolled-back write
            ]);
            echo "not killed";
        '), $signal], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        try {
            for ($i = 0; !is_file($signal . '.loaded'); $i++) {
                $this->assertLessThan(3000, $i, 'the other process reads the segment');
                usleep(10000);
            }
            $db = $this->db($config);
            $this->written = [];
            $this->setFaultHook(function (string $point, array $context) use ($segments) {
                if ($point === 'atomic:renaming' && $context['mode'] === 'derived') {
                    $this->written[] = basename($context['path']);
                }
                if ($point === 'rollback:derived') {
                    chmod($segments, 0555); // the data file can be cut, no file of the directory can be removed
                }
            });
            try {
                $result = $db->bulkWrite('t', [
                    ['update', ['key' => 0], ['set' => ['n' => 'y']]],
                    ['update', ['key' => 1], ['set' => ['p' => $long]]],
                    ['update', ['v' => 'b'], ['inc' => ['n' => 1]]], // the field index is built, and with it the segment's checkpoint
                ]);
            } finally {
                chmod($segments, 0755);
                $this->setFaultHook(null);
            }
            $this->assertSame(2, $result['op'] ?? null, json_encode($result));
            $this->assertTrue($db->getDurability()['lastOperation']['pendingRecovery'] ?? null, 'the undo could not finish');
            $this->assertContains('main.kix', $this->written, 'the checkpoint was written inside the write');
            $this->assertFileExists($this->dbPath('t', 'kix'), 'and the undo could not remove it');
            clearstatcache();
            $this->assertSame($size, filesize($this->dbPath('t', 'data')), 'the undo cut the lines');
            \noneDB::clearStaticCache(); // this process holds nothing of the database from here on
            touch($signal . '.go');
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($child);
            @unlink($signal . '.loaded');
            @unlink($signal . '.go');
        }
        $this->assertSame('', $output, 'the other process was killed at its commit');
        clearstatcache();
        $this->assertGreaterThan($size + 300, filesize($this->dbPath('t', 'data')), 'its lines are there');

        $db = $this->db($config);
        $this->assertSame([['v' => 'c', 'n' => 'y', 'key' => 2]], $db->find('t', ['key' => 2]));
        $this->assertSame([['v' => 'a', 'n' => 'x', 'key' => 0]], $db->find('t', ['key' => 0]));
        $this->assertSame($long, $db->find('t', ['key' => 1])[0]['p']);
        $this->assertSame(['x', 'x', 'y', 'x', 'x', 'x'], array_column($db->find('t', ['key' => [0, 1, 2, 3, 4, 5]]), 'n'));
        $this->assertSame(6, $db->count('t'));
        $this->assertTrue($db->checkIntegrity('t')['ok']);
    }

    /**
     * @test
     * The recovery of a writer that died in one shard (journal j=…, STORAGE_FORMAT.md §7.3) recounts and checks that
     * shard; only a full recovery (J: nothing is known of what was left) drops the global indexes
     */
    public function onlyAFullRecoveryDropsTheGlobalIndexes(): void
    {
        $this->indexed(['shardSize' => 2]);
        $path = $this->dbPath('t', 'gfx', 'v');
        $token = Formats::readGlobalFieldFile($path)[0]['w'];
        $state = $this->lockState('t');
        $this->writeLockState('t', $state['gen'] . ':' . $state['epoch'] . ' j=s0');
        $db = $this->db(['shardSize' => 2]);
        $this->assertAsBefore($db, 'after the recovery of shard 0');
        $this->assertSame([], $this->lockState('t')['flags']);
        $this->assertSame($token, Formats::readGlobalFieldFile($path)[0]['w'], 'the global index is the one that was there');

        $state = $this->lockState('t');
        $this->writeLockState('t', $state['gen'] . ':' . $state['epoch'] . ' J');
        $db = $this->db(['shardSize' => 2]);
        $this->assertSame(6, $db->count('t'));
        $this->assertSame([], $this->lockState('t')['flags']);
        $this->assertFileDoesNotExist($path, 'dropped by the full recovery');
        $this->assertAsBefore($db, 'after the full recovery');
        $this->assertNotSame($token, Formats::readGlobalFieldFile($path)[0]['w'], 'made again by the lookups');
    }

    /**
     * @test
     * What a full recovery removes and what it keeps (STORAGE_FORMAT.md §7.3): the global indexes go; a segment's
     * field index or spatial index goes when it says it covers more bytes than the segment has (also one of a
     * segment that isn't there, and the checkpoint of such a segment: it has no bytes at all); every other derived
     * file stays the file it was.
     * (A checkpoint that covers too much of a segment that is there: aCheckpointTheRollbackCouldNotRemoveNeverFitsAgain.
     * A process that reads such a checkpoint finds it too long by itself, and makes the segment's indexes again.)
     */
    public function aFullRecoveryRemovesWhatTheDataDoesNotBearOutAndNothingElse(): void
    {
        $config = ['shardSize' => 2];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['v' => chr(97 + $i), 'loc' => ['type' => 'Point', 'coordinates' => [29.0 + $i / 100, 41.0]]];
        }, range(0, 5)));
        $this->assertTrue($db->createFieldIndex('t', 'v')['success']);
        $this->assertTrue($db->createSpatialIndex('t', 'loc')['success']);
        $this->assertCount(1, $db->find('t', ['v' => 'a']));
        $this->assertCount(6, $db->withinDistance('t', 'loc', 29.0, 41.0, 100000));
        \noneDB::clearStaticCache();
        $db = null;
        $path = function (string $kind, ?int $shard = null): string {
            return $kind === 'kix' ? $this->dbPath('t', 'kix', $shard) : $this->dbPath('t', $kind, $kind[strlen($kind) - 2] === 'f' ? 'v' : 'loc', $shard);
        };
        foreach ([0, 1, 2] as $shard) {
            foreach (['kix', 'fx', 'rx'] as $kind) {
                $this->assertFileExists($path($kind, $shard));
            }
        }
        $this->assertFileExists($path('gfx'));
        $this->assertFileExists($path('grx'));

        // Shard 1: its field index and its spatial index say they cover a line more than the shard has.
        // Shard 7 is not there, a field index of it is.
        $beyond = function (int $shard): int {
            return filesize($this->dbPath('t', 'data', $shard)) + 30;
        };
        [$header, $map] = Formats::readFieldIndexFile($path('fx', 1));
        $header['s'] = $beyond(1);
        Formats::writeFieldIndexFile($path('fx', 1), $header, $map);
        Formats::writeFieldIndexFile(dirname($path('fx', 1)) . '/s7.v.fx', $header, $map);
        $this->assertTrue(copy($path('kix', 1), dirname($path('kix', 1)) . '/s7.kix')); // ... and a checkpoint: it covers bytes of a segment that has none
        [$header, $nodes] = Formats::readRTreeFile($path('rx', 1));
        $header['s'] = $beyond(1);
        Formats::writeRTreeFile($path('rx', 1), $header, $nodes);
        $this->assertSame($beyond(1), Formats::readFieldIndexFile($path('fx', 1))[0]['s']);
        $this->assertSame($beyond(1), Formats::readRTreeFile($path('rx', 1))[0]['s']);
        $kept = [];
        foreach ([$path('kix', 0), $path('fx', 0), $path('rx', 0), $path('kix', 1), $path('kix', 2), $path('fx', 2), $path('rx', 2)] as $file) {
            $kept[$file] = [fileinode($file), sha1_file($file)];
        }

        $state = $this->lockState('t');
        $this->writeLockState('t', $state['gen'] . ':' . $state['epoch'] . ' J');
        $db = $this->db($config);
        $this->assertSame(6, $db->count('t')); // the session recovers the database first; a count builds no index
        $this->assertSame([], $this->lockState('t')['flags']);
        clearstatcache();
        $this->assertFileDoesNotExist($path('gfx'));
        $this->assertFileDoesNotExist($path('grx'));
        $this->assertFileDoesNotExist($path('fx', 1));
        $this->assertFileDoesNotExist($path('rx', 1));
        $this->assertFileDoesNotExist(dirname($path('fx', 1)) . '/s7.v.fx');
        $this->assertFileDoesNotExist(dirname($path('kix', 1)) . '/s7.kix');
        foreach ($kept as $file => [$inode, $hash]) {
            $this->assertFileExists($file);
            $this->assertSame([$inode, $hash], [fileinode($file), sha1_file($file)], basename($file) . ' is the file it was');
        }
        // Every lookup answers from the data
        foreach (range(0, 5) as $i) {
            $this->assertSame([$i], array_column($db->find('t', ['v' => chr(97 + $i)]), 'key'));
        }
        $this->assertCount(6, $db->withinDistance('t', 'loc', 29.0, 41.0, 100000));
        $this->assertTrue($db->checkIntegrity('t')['ok']);
    }

    /**
     * @test
     * The counters of deleted records (shards.json, getShardInfo(), compact()) count what is deleted: after a
     * rollback what was deleted before the write, whatever the write deleted, in every shard
     */
    public function theDeletedCountersAreAsBeforeAfterARolledBackDelete(): void
    {
        $db = $this->indexed(['shardSize' => 2]);
        $deleted = function (): array {
            $meta = json_decode((string)file_get_contents($this->dbPath('t', 'shards')), true);
            return [$meta['deletedCount'], array_column($meta['shards'], 'deleted', 'id'), $meta['totalRecords'], array_column($meta['shards'], 'count', 'id')];
        };
        $this->assertSame([0, [0 => 0, 1 => 0, 2 => 0], 6, [0 => 2, 1 => 2, 2 => 2]], $deleted());
        $this->refusedAfterADelete($db, 0, 'c');
        $this->assertSame([0, [0 => 0, 1 => 0, 2 => 0], 6, [0 => 2, 1 => 2, 2 => 2]], $deleted());
        $this->assertSame(0, $db->getShardInfo('t')['deletedCount'], 'same process');
        $this->assertSame(6, $db->getShardInfo('t')['totalRecords']);
        \noneDB::clearStaticCache();
        $db = $this->db(['shardSize' => 2]);
        $this->assertSame(0, $db->getShardInfo('t')['deletedCount'], 'another process');
        $this->assertSame(0, $db->compact('t')['freedSlots']);
        $this->assertAsBefore($db, 'after compact()');

        // Deletes that are committed count; a write that deletes in two shards (twice in one of them) and is
        // rolled back leaves every counter where it was
        $this->assertSame(['n' => 1], $db->delete('t', ['key' => 5]));
        $this->assertSame([1, [0 => 0, 1 => 0, 2 => 1], 5, [0 => 2, 1 => 2, 2 => 1]], $deleted());
        $result = $db->bulkWrite('t', [
            ['delete', ['key' => 4]],
            ['delete', ['key' => 0]],
            ['delete', ['key' => 1]],
            ['update', ['v' => 'c'], ['inc' => ['n' => 1]]],
        ]);
        $this->assertSame(3, $result['op'] ?? null, json_encode($result));
        $this->assertSame([1, [0 => 0, 1 => 0, 2 => 1], 5, [0 => 2, 1 => 2, 2 => 1]], $deleted());
        $this->assertSame(1, $db->getShardInfo('t')['deletedCount']);
        $this->assertSame(5, $db->getShardInfo('t')['totalRecords']);
        // The same deletes committed
        $this->assertSame(['results' => [['n' => 1], ['n' => 1], ['n' => 1]]], $db->bulkWrite('t', [
            ['delete', ['key' => 4]], ['delete', ['key' => 0]], ['delete', ['key' => 1]],
        ]));
        $this->assertSame([4, [0 => 2, 1 => 0, 2 => 2], 2, [0 => 0, 1 => 2, 2 => 0]], $deleted());
        $this->assertSame(4, $db->compact('t')['freedSlots']);
    }

    /**
     * @test
     * ... and after a delete() that fails: a write without a journal, whose rollback alone undoes it. It deletes in
     * one shard (its counters are written), appends to a second one and fails there: every counter is what it was
     * before the call, in the file and for the next session of any process.
     */
    public function theDeletedCountersAreAsBeforeAfterADeleteThatFails(): void
    {
        $db = $this->indexed(['shardSize' => 2]);
        $deleted = function (): array {
            $meta = json_decode((string)file_get_contents($this->dbPath('t', 'shards')), true);
            return [$meta['deletedCount'], array_column($meta['shards'], 'deleted', 'id'), $meta['totalRecords'], array_column($meta['shards'], 'count', 'id')];
        };
        $this->assertSame(['n' => 1], $db->delete('t', ['key' => 5]));
        $before = [1, [0 => 0, 1 => 0, 2 => 1], 5, [0 => 2, 1 => 2, 2 => 1]];
        $this->assertSame($before, $deleted());
        $appends = 0;
        $counted = [];
        $this->setFaultHook(function (string $point, array $context) use (&$appends, &$counted, $deleted) {
            if ($point === 'append:after' && ++$appends === 2) {
                $counted = $deleted(); // what the write had counted when it failed
                throw new \RuntimeException('the second shard cannot be written');
            }
        });
        try {
            $db->delete('t', ['key' => [0, 1, 2]]); // keys 0 and 1: shard 0; key 2: shard 1
            $this->fail('the failure reaches the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('the second shard cannot be written', $e->getMessage());
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertSame([3, [0 => 2, 1 => 0, 2 => 1], 3, [0 => 0, 1 => 2, 2 => 1]], $counted, 'the deletes of the first shard were counted inside the write');
        $this->assertSame($before, $deleted(), 'the rollback put every counter back');
        $this->assertSame('rolled_back', $db->getDurability()['lastOperation']['outcome']);
        $this->assertSame([1, 5], [$db->getShardInfo('t')['deletedCount'], $db->getShardInfo('t')['totalRecords']], 'the same process, after the recovery of the shards the write had noted');
        $this->assertSame($before, $deleted());
        \noneDB::clearStaticCache();
        $db = $this->db(['shardSize' => 2]);
        $this->assertSame([1, 5], [$db->getShardInfo('t')['deletedCount'], $db->getShardInfo('t')['totalRecords']], 'another process');
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], array_column($db->find('t', 0), 'v'));
        $this->assertSame(1, $db->compact('t')['freedSlots'], 'the one record that is deleted');
        $this->assertTrue($db->checkIntegrity('t')['ok']);
    }
    /**
     * @test
     * What the process holds of the spatial indexes goes with a rolled-back write as well: the tree of a segment and,
     * in the sharded layout, the boxes of the shards. The write brings the only far point near (the box of its
     * shard shrinks), a spatial query from inside it makes the lost indexes again over that line, and it is
     * refused. Then another process writes lines of the same length and the same end to that segment: the data file
     * looks as it did inside the rolled-back write (STORAGE_FORMAT.md §6.5: size, and the checksum of the last 256
     * bytes), so an index the first process had kept would fit it and answer for a point that never moved.
     * @dataProvider layouts
     */
    public function theSpatialIndexesOfARolledBackWriteDoNotFitALaterWriteWithTheSameEnd(array $config, ?int $shard): void
    {
        $point = function (float $lon, float $lat): array {
            return ['type' => 'Point', 'coordinates' => [$lon, $lat]];
        };
        $config += ['autoCompactThreshold' => 1000]; // the lines stay where they were written
        $db = $this->db($config);
        // keys 0 to 4 on a line near the origin, key 5 far away (sharded: keys 4 and 5 are the last shard)
        $this->assertSame(6, $db->insert('t', [
            ['v' => 'a', 'n' => 'x', 'loc' => $point(0.5, 0.5)], ['v' => 'b', 'n' => 'x', 'loc' => $point(1.5, 0.5)],
            ['v' => 'c', 'n' => 'x', 'loc' => $point(2.5, 0.5)], ['v' => 'd', 'n' => 'x', 'loc' => $point(3.5, 0.5)],
            ['v' => 'e', 'n' => 'x', 'loc' => $point(4.5, 0.5)], ['v' => 'f', 'n' => 'x', 'loc' => $point(60.5, 60.5)],
        ])['n']);
        $this->assertTrue($db->createSpatialIndex('t', 'loc')['success']);
        $answers = function (\noneDB $db): array {
            $keys = function (array $records): array {
                $keys = array_column($records, 'key');
                sort($keys);
                return $keys;
            };
            return [
                'far away' => $keys($db->withinBBox('t', 'loc', 59.0, 59.0, 61.0, 61.0)),
                'near the origin' => $keys($db->withinBBox('t', 'loc', -1.0, -1.0, 5.0, 1.0)),
                'everything' => $keys($db->withinBBox('t', 'loc', -180.0, -90.0, 180.0, 90.0)),
                'the nearest to the far point' => $keys($db->nearest('t', 'loc', 60.5, 60.5, 1)),
                'around the far point' => $keys($db->withinDistance('t', 'loc', 60.5, 60.5, 50000)),
            ];
        };
        $truth = [
            'far away' => [5], 'near the origin' => [0, 1, 2, 3, 4], 'everything' => [0, 1, 2, 3, 4, 5],
            'the nearest to the far point' => [5], 'around the far point' => [5],
        ];
        $this->assertSame($truth, $answers($db), 'every index file exists');
        $segment = $shard === null ? null : 2;
        $size = filesize($this->dbPath('t', 'data', $segment));
        $long = str_repeat('p', 300);
        // The index files are lost, and no process holds them: the query inside the write makes them
        unset($db);
        foreach (glob($this->dbPath('t', 'gen') . 'spatial/*') ?: [] as $file) {
            $this->lose($file);
        }
        $db = $this->db($config);

        $appends = 0;
        $inside = null;
        $this->written = [];
        $this->setFaultHook(function (string $point, array $context) use ($db, &$appends, &$inside) {
            if ($point === 'atomic:renaming' && $context['mode'] === 'derived') {
                $this->written[] = basename($context['path']);
            }
            if ($point === 'append:after' && ++$appends === 2) {
                $inside = array_column($db->withinBBox('t', 'loc', -1.0, -1.0, 10.0, 1.0), 'key');
            }
        });
        $result = $db->bulkWrite('t', [
            ['update', ['key' => 5], ['set' => ['loc' => $point(9.5, 0.5)]]],  // the far point comes near
            ['update', ['key' => 4], ['set' => ['p' => $long]]],
            ['update', ['key' => 0], ['inc' => ['n' => 1]]],                   // refused: n is no number
        ]);
        $this->setFaultHook(null);
        $this->assertSame(2, $result['op'] ?? null, json_encode($result));
        sort($inside);
        $this->assertSame([0, 1, 2, 3, 4, 5], $inside, 'the query inside the write saw the point where the write had put it');
        $this->assertContains(($shard === null ? 'main' : 's2') . '.loc.rx', $this->written, 'the tree of the segment was made inside the write');
        clearstatcache();
        $this->assertSame($size, filesize($this->dbPath('t', 'data', $segment)), 'the rollback cut the lines');

        // Another process: a line as long as the first of the rolled-back write (another record of the segment), then
        // the same last line
        $this->assertSame('2', $this->runChild('$db = ' . $this->childDb($config) . ';
            echo count($db->bulkWrite("t", [
                ["update", ["key" => 4], ["set" => ["n" => "y"]]],
                ["update", ["key" => 4], ["set" => ["p" => str_repeat("p", 300)]]],
            ])["results"]);'));
        clearstatcache();
        $lines = $this->dataLines($this->dbPath('t', 'data', $segment));
        $this->assertSame(
            strlen(json_encode(['v' => 'f', 'n' => 'x', 'loc' => $point(9.5, 0.5), 'key' => 5])),
            strlen(json_encode(['v' => 'e', 'n' => 'y', 'loc' => $point(4.5, 0.5), 'key' => 4])),
            'the line of the other process is as long as the one that was cut'
        );
        $this->assertSame([[4, 'y'], [4, 'y']], array_map(function (string $line) {
            $record = json_decode($line, true);
            return [$record['key'], $record['n']];
        }, array_slice($lines, -2)), 'its two lines are the last of the segment');
        $this->assertSame($size + strlen($lines[count($lines) - 2]) + strlen($lines[count($lines) - 1]) + 2, filesize($this->dbPath('t', 'data', $segment)));

        $this->assertSame($truth, $answers($db), 'the process that held the indexes of the rolled-back write');
        $this->assertTrue($db->checkIntegrity('t')['ok']);
        \noneDB::clearStaticCache();
        $this->assertSame($truth, $answers($this->db($config)), 'another process');
    }

    /**
     * @test
     * The boxes of the shards that a rolled-back write changed in memory go with the write at once, not at the end of
     * its session: a spatial query that runs later in the same session (code that runs inside a session, as an error
     * handler may: the session hook) answers from the data as it is after the rollback (docs/DURABILITY.md §4). The
     * write brings the only far point near (the box of its shard shrinks), a spatial query inside it makes the lost
     * tree of that shard again over that line, and it is refused; then the same session asks for the far point.
     */
    public function theBoxesOfARolledBackWriteDoNotAnswerLaterInItsSession(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to query inside a session');
        $point = function (float $lon, float $lat): array {
            return ['type' => 'Point', 'coordinates' => [$lon, $lat]];
        };
        $config = ['shardSize' => 2, 'autoCompactThreshold' => 1000];
        $db = $this->db($config);
        // keys 0 to 4 on a line near the origin, key 5 far away; keys 4 and 5 are the last shard
        $this->assertSame(6, $db->insert('t', [
            ['v' => 'a', 'n' => 'x', 'loc' => $point(0.5, 0.5)], ['v' => 'b', 'n' => 'x', 'loc' => $point(1.5, 0.5)],
            ['v' => 'c', 'n' => 'x', 'loc' => $point(2.5, 0.5)], ['v' => 'd', 'n' => 'x', 'loc' => $point(3.5, 0.5)],
            ['v' => 'e', 'n' => 'x', 'loc' => $point(4.5, 0.5)], ['v' => 'f', 'n' => 'x', 'loc' => $point(60.5, 60.5)],
        ])['n']);
        $this->assertTrue($db->createSpatialIndex('t', 'loc')['success']);
        $far = function (\noneDB $db): array {
            $keys = array_column($db->withinBBox('t', 'loc', 59.0, 59.0, 61.0, 61.0), 'key');
            sort($keys);
            return $keys;
        };
        $this->assertSame([5], $far($db), 'every index file exists');
        // The tree of the last shard is lost, and no process holds it: the query inside the write makes it again, and
        // puts its box in the global index, which the process believes (its file was written under the epoch in use)
        unset($db);
        $this->lose($this->dbPath('t', 'rx', 'loc', 2));
        $db = $this->db($config);

        $appends = 0;
        $inside = null;
        $this->written = [];
        $this->setFaultHook(function (string $point, array $context) use ($db, &$appends, &$inside) {
            if ($point === 'atomic:renaming' && $context['mode'] === 'derived') {
                $this->written[] = basename($context['path']);
            }
            if ($point === 'append:after' && ++$appends === 2) {
                $inside = array_column($db->withinBBox('t', 'loc', -1.0, -1.0, 10.0, 1.0), 'key');
            }
        });
        $result = null;
        $later = null;
        $done = false;
        Testing::set('sessionHook', function ($at, $dbname) use (&$done, &$result, &$later, $db, $far, $point) {
            if ($at === 'begin' && $dbname === 't' && !$done) {
                $done = true;
                $result = $db->bulkWrite('t', [
                    ['update', ['key' => 5], ['set' => ['loc' => $point(9.5, 0.5)]]],  // the far point comes near
                    ['update', ['key' => 4], ['set' => ['p' => str_repeat('p', 300)]]],
                    ['update', ['key' => 0], ['inc' => ['n' => 1]]],                   // refused: n is no number
                ]);
                $later = $far($db);
            }
        });
        try {
            $this->assertSame(6, $db->count('t'), 'the operation whose session the hook runs in');
        } finally {
            Testing::set('sessionHook', null);
            $this->setFaultHook(null);
        }
        $this->assertTrue($done, 'the hook ran inside the session');
        $this->assertSame(2, $result['op'] ?? null, json_encode($result));
        sort($inside);
        $this->assertSame([0, 1, 2, 3, 4, 5], $inside, 'the query inside the write saw the point where the write had put it');
        $this->assertContains('s2.loc.rx', $this->written, 'the tree of the last shard was made inside the write');
        $this->assertSame([5], $later, 'the same session, after the rollback');
        $this->assertSame([5], $far($db), 'the next session');
        \noneDB::clearStaticCache();
        $this->assertSame([5], $far($this->db($config)), 'another process');
    }
}
