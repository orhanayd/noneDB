<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * A global field index (STORAGE_FORMAT.md §6.5.2) has room for a number of shards (`width`) and of values per shard
 * (`bits` / 32). A shard that needs more makes the file grow: it is made again from every shard when the lock session
 * ends. Until then the index says of the shard what its file says (the filter it has there, for the bytes that filter
 * was made of; nothing of a shard without one): a lookup of the session reads the shard, or its lines since.
 *
 * Found by an independent review of the engine (2026-11-27), in 4.0.0 too: the shard got its entry at once and its
 * filter only at the end of the session, so every later lookup of the same session skipped it. A unique rule then
 * accepted a value the shard held, and a write by filter missed its records. It shows in the first operations of a
 * process on the file (later the process answers from its exact map), and always under a web SAPI.
 */
class GlobalFieldIndexGrowthTest extends RegressionTestCase
{
    private const CONFIG = ['shardingEnabled' => true, 'shardSize' => 10];

    /** A process that holds nothing of the database (its first operations on the global index) */
    private function newProcess(): \noneDB
    {
        \noneDB::clearStaticCache();
        return $this->db(self::CONFIG);
    }

    private function header(string $name, string $field): array
    {
        return json_decode((string)strtok((string)file_get_contents($this->dbPath($name, 'gfx', $field)), "\n"), true);
    }

    /**
     * @test The ninth shard (id 8) of an index made for eight: the first record of an insert makes the shard's field
     * index (the unique rule looks the value up), the second record's value is in that shard
     */
    public function aUniqueRuleHoldsInAShardTheIndexHasNoRoomForYet(): void
    {
        $db = $this->db(self::CONFIG);
        $this->assertSame(['ok' => true], $db->setRules('m', ['unique' => ['email']]));
        for ($i = 0; $i < 80; $i += 10) {
            $this->assertSame(10, $db->insert('m', array_map(function ($n) {
                return ['email' => "user$n@example.org"];
            }, range($i, $i + 9)))['n']);
        }
        $this->assertSame(['n' => 1, 'keys' => [80]], $db->insert('m', ['email' => 'dup@example.org'])); // shard 8
        $this->assertSame(8, $this->header('m', 'email')['width'], 'the index was made for eight shards');

        $db = $this->newProcess();
        $this->assertSame(
            ['n' => 0, 'error' => "unique: 'email' already holds \"dup@example.org\""],
            $db->insert('m', [['email' => 'new@example.org'], ['email' => 'dup@example.org']])
        );
        $this->assertSame([80], array_column($db->find('m', ['email' => 'dup@example.org']), 'key'));
        $this->assertSame([], $db->find('m', ['email' => 'new@example.org']), 'nothing of the refused insert stays');
        $this->assertSame(81, $db->count('m'));
        $report = $this->newProcess()->checkIntegrity('m');
        $this->assertSame([true, true], [$report['ok'], $report['rules']['ok']]);
        // A session that failed writes nothing of the index (LockManager::flushPendingGlobals()): the file is as it
        // was, without the shard, so every later process reads that shard and the rule holds there too
        $header = $this->header('m', 'email');
        $this->assertSame(8, $header['width']);
        $this->assertArrayNotHasKey('8', $header['sh']);
        $this->assertSame(
            ['n' => 0, 'error' => "unique: 'email' already holds \"dup@example.org\""],
            $this->newProcess()->insert('m', ['email' => 'dup@example.org'])
        );
    }

    /**
     * @test The same without rules: two writes by a filter on the field in one bulkWrite; the first one makes the new
     * shard's field index, the second one's records are in that shard
     */
    public function aWriteByFilterReachesAShardTheIndexHasNoRoomForYet(): void
    {
        $db = $this->db(self::CONFIG);
        $this->assertTrue($db->createFieldIndex('c', 'city')['success']);
        for ($i = 0; $i < 80; $i += 10) {
            $db->insert('c', array_map(function ($n) {
                return ['city' => $n % 2 ? 'A' : 'B'];
            }, range($i, $i + 9)));
        }
        $this->assertCount(40, $db->find('c', ['city' => 'A']));
        $this->assertSame(['n' => 3, 'keys' => [80, 81, 82]], $db->insert('c', [['city' => 'Y'], ['city' => 'Y'], ['city' => 'Y']])); // shard 8
        $this->assertSame(8, $this->header('c', 'city')['width']);

        $db = $this->newProcess();
        $this->assertSame(['results' => [['n' => 40], ['n' => 3]]], $db->bulkWrite('c', [
            ['update', ['city' => 'A'], ['set' => ['t' => 1]]],
            ['delete', ['city' => 'Y']],
        ]));
        $this->assertSame(0, $db->count('c', ['city' => 'Y']));
        $this->assertSame(80, $db->count('c'));
        // the file grew when that session ended: it has room for the shard now, and names it
        $header = $this->header('c', 'city');
        $this->assertSame(16, $header['width']);
        $this->assertArrayHasKey('8', $header['sh']);
        $this->assertSame([], $this->newProcess()->find('c', ['city' => 'Y']));
        $this->assertTrue($db->checkIntegrity('c')['ok']);
    }

    /**
     * @test The other way a file has to grow: a shard with more values than the index has bits for (32 a value). Its
     * field index was lost and is made again by the first lookup of a session; the next lookup of that session looks
     * for a value only that shard holds.
     */
    public function aWriteByFilterReachesAShardWithMoreValuesThanTheIndexHasBitsFor(): void
    {
        $db = $this->db(self::CONFIG);
        $this->assertTrue($db->createFieldIndex('v', 'city')['success']);
        $db->insert('v', array_map(function ($n) {
            return ['city' => $n % 2 ? 'A' : 'B'];
        }, range(0, 24))); // shards 0 and 1 are full, shard 2 holds the keys 20 … 24
        $this->assertCount(12, $db->find('v', ['city' => 'A']));
        $header = $this->header('v', 'city');
        $this->assertSame(64, $header['bits'], 'room for two values a shard');
        $this->assertSame(['0', '1', '2'], array_map('strval', array_keys($header['sh'])));
        // Three more values in shard 2 (five in all: 160 bits where the file has 64), written by key
        foreach ([20 => 'C', 22 => 'D', 24 => 'E'] as $key => $city) {
            $this->assertSame(['n' => 1], $db->update('v', [['key' => $key], ['set' => ['city' => $city]]]));
        }
        // ... and the shard's field index is lost (a derived file: made again when it is asked for)
        \noneDB::clearStaticCache();
        $fx = $this->dbPath('v', 'fx', 'city', 2);
        $this->assertFileExists($fx);
        unlink($fx);

        $db = $this->newProcess();
        $this->assertSame(['results' => [['n' => 12], ['n' => 1]]], $db->bulkWrite('v', [
            ['update', ['city' => 'A'], ['set' => ['t' => 1]]], // keys 1, 3, …, 23: reads shard 2 and makes its index again
            ['delete', ['city' => 'E']],                         // key 24, only in shard 2
        ]));
        $this->assertSame([], $db->find('v', ['city' => 'E']));
        $this->assertSame(24, $db->count('v'));
        $this->assertSame([20], array_column($this->newProcess()->find('v', ['city' => 'C']), 'key'));
        $this->assertGreaterThanOrEqual(128, $this->header('v', 'city')['bits'], 'the file grew when the session ended');
        $this->assertTrue($db->checkIntegrity('v')['ok']);
    }
}
