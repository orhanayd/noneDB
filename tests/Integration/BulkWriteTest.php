<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * bulkWrite() (v4.1 SPEC §6): several writes of one database as one operation, in order, each seeing the ones
 * before it; checked first, undone together. Expected results are those of the single calls (SPEC §3, §4, §6).
 */
class BulkWriteTest extends RegressionTestCase
{
    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 2]],
        ];
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function theWritesRunInOrderAsOneOperation(array $config): void
    {
        $db = $this->db($config);
        $db->insert('b', [['a' => 0]]);
        $result = $db->bulkWrite('b', [
            ['insert', [['a' => 1], ['a' => 2]]],
            ['update', ['a' => 1], ['inc' => ['n' => 5]]],
            ['update', ['a' => 9], ['set' => ['z' => 1]], ['upsert' => true]],
            ['delete', ['a' => 2]],
            ['update', ['a' => ['$gte' => 1]], ['inc' => ['n' => 1]]],
            ['insert', ['a' => 3]],
        ]);
        $this->assertSame(['results' => [
            ['n' => 2, 'keys' => [1, 2]],
            ['n' => 1],
            ['n' => 0, 'upserted' => 3],
            ['n' => 1],
            ['n' => 2],
            ['n' => 1, 'keys' => [4]],
        ]], $result);
        $this->assertSame([
            ['a' => 0, 'key' => 0],
            ['a' => 1, 'n' => 6, 'key' => 1],
            ['a' => 9, 'z' => 1, 'n' => 1, 'key' => 3],
            ['a' => 3, 'key' => 4],
        ], $db->find('b', 0));
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['bulkWrite', 'committed'], [$last['op'], $last['outcome']]);
        $this->assertSame(['results' => []], $db->bulkWrite('b', []));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aRefusedEntryUndoesTheWholeBulk(array $config): void
    {
        $db = $this->db($config);
        $db->insert('b', [['a' => 0, 's' => 'x'], ['a' => 1]]);
        $before = $db->find('b', 0);
        $result = $db->bulkWrite('b', [
            ['insert', [['a' => 2], ['a' => 3], ['a' => 4]]],
            ['update', ['a' => 1], ['set' => ['done' => true]]],
            ['update', ['a' => 0], ['inc' => ['s' => 1]]],
            ['delete', []],
        ]);
        $this->assertSame(['results' => [], 'error' => "inc: 's' of record 0 is not a number", 'op' => 2], $result);
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['bulkWrite', 'rolled_back'], [$last['op'], $last['outcome']]);
        $this->assertSame($before, $db->find('b', 0));
    }

    /**
     * @test
     */
    public function entriesAreCheckedBeforeAnythingIsWritten(): void
    {
        $db = $this->db();
        $db->insert('b', [['a' => 1]]);
        $before = $db->find('b', 0);
        $check = 'Please check your bulkWrite parameters';
        $invalid = [
            'not a list' => [['x' => ['insert', ['a' => 2]]], $check, null],
            'not an array' => ['x', $check, null],
            'entry not a list' => [[['insert', ['a' => 2]], 'x'], $check, 1],
            'unknown name' => [[['insert', ['a' => 2]], ['upsert', [], []]], $check, 1],
            'insert without data' => [[['insert']], $check, 0],
            'delete with too much' => [[['delete', [], []]], $check, 0],
            'update without operators' => [[['update', ['a' => 1]]], $check, 0],
            'insert error' => [[['update', ['a' => 1], ['set' => ['b' => 1]]], ['insert', ['key' => 5]]], 'You cannot set key name to key', 1],
            'insert of nothing' => [[['insert', []]], 'insert data must not be empty', 0],
            'update error' => [[['update', ['a' => 1], ['bad' => ['b' => 1]]]], "unknown update operator 'bad'", 0],
            'upsert by key' => [[['update', ['key' => 0], ['set' => ['b' => 1]], ['upsert' => true]]], 'upsert filter cannot contain key', 0],
            'delete of a non-filter' => [[['delete', 'x']], 'Please check your delete parameters', 0],
        ];
        foreach ($invalid as $label => [$ops, $error, $at]) {
            $this->assertSame(['results' => [], 'error' => $error, 'op' => $at], $db->bulkWrite('b', $ops), $label);
        }
        foreach ([
            [['delete', ['a' => ['$bad' => 1]]]],
            [['update', ['a' => ['$gt' => 1, 'x' => 2]], ['set' => ['b' => 1]]]],
            [['update', ['a' => 1], ['set' => ['b' => 1]], ['upsert' => 'yes']]],
            [['update', ['a' => 1], ['set' => ['b' => 1]], ['multi' => true]]],
        ] as $i => $ops) {
            try {
                $db->bulkWrite('b', $ops);
                $this->fail("call $i");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('noneDB: ', $e->getMessage(), "call $i");
            }
        }
        $this->assertSame($before, $db->find('b', 0));
        $this->assertSame('insert', $db->getDurability()['lastOperation']['op'], 'nothing written: no operation');
        // A database that doesn't exist and can't be created: the insert is refused
        $strict = $this->db(['autoCreateDB' => false]);
        $this->assertSame(['results' => [], 'error' => 'Database does not exist', 'op' => 0], $strict->bulkWrite('none', [['insert', ['a' => 1]]]));
        $this->assertFalse($strict->checkDB('none'));
    }

    /**
     * @test
     */
    public function theWriteBufferIsFlushedFirstAndInsertsAreDirect(): void
    {
        $db = $this->db(['bufferEnabled' => true]);
        $this->assertSame(['n' => 2], $db->insert('b', [['a' => 1], ['a' => 2]]), 'buffered');
        // An insert first: the buffered records get their keys before it (0, 1), the update after it sees all three
        $this->assertSame(
            ['results' => [['n' => 1, 'keys' => [2]], ['n' => 1], ['n' => 3]]],
            $db->bulkWrite('b', [['insert', ['a' => 3]], ['update', ['a' => 2], ['set' => ['seen' => true]]], ['update', [], ['inc' => ['v' => 1]]]])
        );
        $this->assertSame(
            [['a' => 1, 'v' => 1, 'key' => 0], ['a' => 2, 'seen' => true, 'v' => 1, 'key' => 1], ['a' => 3, 'v' => 1, 'key' => 2]],
            $db->find('b', 0)
        );
        $this->assertSame(['exists' => false, 'size' => 0, 'records' => 0], $db->getBufferInfo('b')['buffers']['main'], 'nothing left buffered');
    }

    /**
     * @test a bulkWrite refused after it appended is cut back, and this process reads what the files hold at once:
     * count(), find() and first() don't see the records and changes of the refused entries
     */
    public function aRefusalAfterAppendsLeavesNoTraceInThisProcess(): void
    {
        foreach (['single' => [['shardingEnabled' => false], 3], 'sharded' => [['shardSize' => 4], 6]] as $layout => [$config, $n]) {
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $values = array_slice(['a', 'b', 'c', 'd', 'e', 'f'], 0, $n);
            $db->insert('t', array_map(function ($v) {
                return ['v' => $v];
            }, $values));
            $db->createFieldIndex('t', 'v');
            $this->assertSame($n, $db->count('t'));
            $this->assertCount(1, $db->find('t', ['v' => 'a']));
            $r = $db->bulkWrite('t', [
                ['insert', [['v' => 'x'], ['v' => 'y']]],
                ['update', ['v' => 'a'], ['set' => ['w' => 1]]],
                ['update', ['v' => 'b'], ['inc' => ['v' => 1]]],
            ]);
            $this->assertSame(['results' => [], 'error' => "inc: 'v' of record 1 is not a number", 'op' => 2], $r, $layout);
            $this->assertSame($n, $db->count('t'), "$layout: count");
            $this->assertSame([], $db->find('t', ['v' => 'x']), "$layout: find");
            $this->assertSame(['v' => 'a', 'key' => 0], $db->first('t', ['v' => 'a']), "$layout: first");
            $this->assertSame($values, array_column($db->find('t', 0), 'v'), "$layout: every record");
            $this->assertTrue($db->checkIntegrity('t')['ok'], $layout);
        }
    }
}
