<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * Update operators (v4.1 SPEC §1 field paths, §3 operators, §6 insert keys / increment): each case is a stored
 * record, the operators and the record expected after them (worked out from the SPEC, "key" last as stored).
 */
class UpdateOperatorsTest extends RegressionTestCase
{
    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 2]],
        ];
    }

    /** [stored record, operators, record after] */
    public static function cases(): array
    {
        return [
            'set' => [['a' => 1], ['set' => ['a' => 2, 'b' => [1]]], ['a' => 2, 'b' => [1]]],
            'set a new path' => [['a' => 1], ['set' => ['o.p.q' => true]], ['a' => 1, 'o' => ['p' => ['q' => true]]]],
            'set inside an object' => [['o' => ['p' => 1, 'r' => 2]], ['set' => ['o.p' => 5]], ['o' => ['p' => 5, 'r' => 2]]],
            'set: a literal dotted key wins' => [['o.p' => 1, 'o' => ['p' => 2]], ['set' => ['o.p' => 9]], ['o.p' => 9, 'o' => ['p' => 2]]],
            'set a list element' => [['l' => [1, 2]], ['set' => ['l.1' => 7]], ['l' => [1, 7]]],
            'set at the end of a list' => [['l' => [1, 2]], ['set' => ['l.2' => 3]], ['l' => [1, 2, 3]]],
            'set: a.. is a name of its own' => [['a' => 1], ['set' => ['a..b' => 2]], ['a' => 1, 'a..b' => 2]],
            'unset' => [['a' => 1, 'b' => 2, 'o' => ['p' => 1, 'r' => 2]], ['unset' => ['a', 'o.p', 'missing', 'o.zz', 'b.c']],
                ['b' => 2, 'o' => ['r' => 2]]],
            'unset a list element' => [['l' => [1, 2, 3]], ['unset' => ['l.1']], ['l' => [1, null, 3]]],
            'rename' => [['a' => 1, 'b' => 2], ['rename' => ['a' => 'c']], ['b' => 2, 'c' => 1]],
            'rename a missing field' => [['a' => 1], ['rename' => ['x' => 'y']], ['a' => 1]],
            'rename into an object' => [['a' => 1, 'z' => 0], ['rename' => ['a' => 'o.p']], ['z' => 0, 'o' => ['p' => 1]]],
            'rename over a field' => [['a' => 1, 'b' => 2], ['rename' => ['a' => 'b']], ['b' => 1]],
            'inc' => [['v' => 5], ['inc' => ['v' => 3]], ['v' => 8]],
            'inc by a float' => [['v' => 5], ['inc' => ['v' => 0.5]], ['v' => 5.5]],
            'inc a float' => [['v' => 0.1], ['inc' => ['v' => 0.2]], ['v' => 0.1 + 0.2]],
            'inc by a negative amount' => [['v' => 5], ['inc' => ['v' => -7]], ['v' => -2]],
            'inc a missing field' => [['x' => 1], ['inc' => ['v' => 2, 'o.n' => 1]], ['x' => 1, 'v' => 2, 'o' => ['n' => 1]]],
            'mul' => [['v' => 3], ['mul' => ['v' => 4]], ['v' => 12]],
            'mul a float' => [['v' => 1.5], ['mul' => ['v' => 2]], ['v' => 3.0]],
            'mul a missing field (int)' => [['x' => 1], ['mul' => ['v' => 4]], ['x' => 1, 'v' => 0]],
            'mul a missing field (float)' => [['x' => 1], ['mul' => ['v' => 4.0]], ['x' => 1, 'v' => 0.0]],
            'min lower' => [['v' => 5], ['min' => ['v' => 3]], ['v' => 3]],
            'min higher' => [['v' => 5], ['min' => ['v' => 7]], ['v' => 5]],
            'min missing' => [['x' => 1], ['min' => ['v' => 7]], ['x' => 1, 'v' => 7]],
            'min in sort order: numbers before strings' => [['v' => 'a'], ['min' => ['v' => 5]], ['v' => 5]],
            'max in sort order' => [['v' => 5], ['max' => ['v' => 'a']], ['v' => 'a']],
            'max lower' => [['v' => 5], ['max' => ['v' => 2]], ['v' => 5]],
            'push' => [['l' => [1]], ['push' => ['l' => 2]], ['l' => [1, 2]]],
            'push an array as one element' => [['l' => []], ['push' => ['l' => [1, 2]]], ['l' => [[1, 2]]]],
            'push each' => [['l' => [1]], ['push' => ['l' => ['$each' => [2, 3]]]], ['l' => [1, 2, 3]]],
            'push each slice -2' => [['l' => [1]], ['push' => ['l' => ['$each' => [2, 3], '$slice' => -2]]], ['l' => [2, 3]]],
            'push each slice 2' => [['l' => [1]], ['push' => ['l' => ['$each' => [2, 3], '$slice' => 2]]], ['l' => [1, 2]]],
            'push each slice 0' => [['l' => [1]], ['push' => ['l' => ['$each' => [2], '$slice' => 0]]], ['l' => []]],
            'push to a missing field' => [['x' => 1], ['push' => ['l' => 5]], ['x' => 1, 'l' => [5]]],
            'addToSet present' => [['l' => [1, 2]], ['addToSet' => ['l' => 2]], ['l' => [1, 2]]],
            'addToSet each' => [['l' => [1, 2]], ['addToSet' => ['l' => ['$each' => [2, 3, 3, '3']]]], ['l' => [1, 2, 3, '3']]],
            'pull' => [['l' => [1, 2, 1, '1']], ['pull' => ['l' => 1]], ['l' => [2, '1']]],
            'pull in' => [['l' => [1, 2, 1, '1']], ['pull' => ['l' => ['$in' => [1, '1']]]], ['l' => [2]]],
            'pull a missing field' => [['x' => 1], ['pull' => ['l' => 1]], ['x' => 1]],
            'pop last' => [['l' => [1, 2, 3]], ['pop' => ['l' => 1]], ['l' => [1, 2]]],
            'pop first' => [['l' => [1, 2, 3]], ['pop' => ['l' => -1]], ['l' => [2, 3]]],
            'pop empty' => [['l' => []], ['pop' => ['l' => 1]], ['l' => []]],
            'pop missing' => [['x' => 1], ['pop' => ['l' => 1]], ['x' => 1]],
            'several operators in order' => [['a' => 1], ['push' => ['l' => 'x'], 'inc' => ['a' => 1], 'set' => ['b' => 1]],
                ['a' => 2, 'b' => 1, 'l' => ['x']]],
        ];
    }

    /** [stored record, operators, error] (nothing changes) */
    public static function rejections(): array
    {
        return [
            'inc of a string' => [['v' => 'x'], ['inc' => ['v' => 1]], "inc: 'v' of record 0 is not a number"],
            'inc of a numeric string' => [['v' => '5'], ['inc' => ['v' => 1]], "inc: 'v' of record 0 is not a number"],
            'inc overflow' => [['v' => PHP_INT_MAX], ['inc' => ['v' => 1]], "inc: 'v' of record 0 overflows"],
            'mul overflow' => [['v' => PHP_INT_MAX], ['mul' => ['v' => 2]], "mul: 'v' of record 0 overflows"],
            'mul not finite' => [['v' => 1e308], ['mul' => ['v' => 10.0]], "mul: 'v' of record 0 is not finite"],
            'push to a string' => [['l' => 'x'], ['push' => ['l' => 1]], "push: 'l' of record 0 is not a list"],
            'push to an object' => [['l' => ['a' => 1]], ['push' => ['l' => 1]], "push: 'l' of record 0 is not a list"],
            'addToSet to a number' => [['l' => 1], ['addToSet' => ['l' => 1]], "addToSet: 'l' of record 0 is not a list"],
            'pull from a string' => [['l' => 'x'], ['pull' => ['l' => 1]], "pull: 'l' of record 0 is not a list"],
            'pop of an object' => [['l' => ['a' => 1]], ['pop' => ['l' => 1]], "pop: 'l' of record 0 is not a list"],
            'set through a number' => [['o' => 1], ['set' => ['o.p' => 1]], "cannot set 'o.p' of record 0: 'o' is not an object"],
            'set a name in a list' => [['l' => [1]], ['set' => ['l.x' => 1]], "cannot set 'l.x' of record 0: 'l' is a list"],
            'set past the end of a list' => [['l' => [1]], ['set' => ['l.5' => 1]], "cannot set 'l.5' of record 0: 'l' is a list"],
        ];
    }

    /** [operators, error] checked before anything is read */
    public static function invalid(): array
    {
        $check = 'Please check your update parameters';
        return [
            'no operator' => [[], $check],
            'unknown operator' => [['foo' => ['a' => 1]], "unknown update operator 'foo'"],
            'operator without fields' => [['set' => 'x'], $check],
            'set key' => [['set' => ['key' => 1]], $check],
            'set inside key' => [['set' => ['key.x' => 1]], $check],
            'unset key' => [['unset' => ['key']], $check],
            'rename to key' => [['rename' => ['a' => 'key']], $check],
            'unset as a map' => [['unset' => ['a' => true]], $check],
            'same field twice' => [['set' => ['a' => 1], 'inc' => ['a' => 1]], "update paths conflict: 'a' and 'a'"],
            'field inside another' => [['set' => ['a' => 1], 'unset' => ['a.b']], "update paths conflict: 'a' and 'a.b'"],
            'rename target used' => [['rename' => ['a' => 'b'], 'set' => ['b' => 1]], "update paths conflict: 'b' and 'b'"],
            'inc by a string' => [['inc' => ['v' => '1']], "inc needs a finite number for 'v'"],
            'inc by a bool' => [['inc' => ['v' => true]], "inc needs a finite number for 'v'"],
            'inc by NAN' => [['inc' => ['v' => NAN]], "inc needs a finite number for 'v'"],
            'mul by INF' => [['mul' => ['v' => INF]], "mul needs a finite number for 'v'"],
            'pop 2' => [['pop' => ['l' => 2]], "pop needs 1 or -1 for 'l'"],
            'push each of a string' => [['push' => ['l' => ['$each' => 'x']]], "invalid push value for 'l'"],
            'push slice without each' => [['push' => ['l' => ['$slice' => 1]]], "invalid push value for 'l'"],
            'addToSet with slice' => [['addToSet' => ['l' => ['$each' => [1], '$slice' => 1]]], "invalid addToSet value for 'l'"],
            'pull nin' => [['pull' => ['l' => ['$nin' => [1]]]], "invalid pull value for 'l'"],
            'setOnInsert without upsert' => [['setOnInsert' => ['a' => 1]], 'setOnInsert needs upsert'],
            'NAN value' => [['set' => ['a' => NAN]], 'update data cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value)'],
        ];
    }

    private static function withKey(array $record, int $key): array
    {
        $record['key'] = $key;
        return $record;
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function eachOperatorChangesTheRecordAsSpecified(array $config): void
    {
        $db = $this->db($config);
        $i = 0;
        foreach (self::cases() as $label => [$stored, $ops, $after]) {
            $name = 'op' . $i++;
            $db->insert($name, [['other' => true], $stored]);
            $this->assertSame(['n' => 1], $db->update($name, [['key' => 1], $ops]), $label);
            $this->assertSame([['other' => true, 'key' => 0], self::withKey($after, 1)], $db->find($name, 0), $label);
            // The query builder: the same operators
            $db->insert("q$name", [['other' => true], $stored]);
            $this->assertSame(['n' => 1], $db->query("q$name")->where(['key' => 1])->modify($ops), "query $label");
            $this->assertSame(self::withKey($after, 1), $db->find("q$name", ['key' => 1])[0], "query $label");
        }
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function anOperatorThatDoesNotApplyChangesNothing(array $config): void
    {
        $db = $this->db($config);
        $i = 0;
        foreach (self::rejections() as $label => [$stored, $ops, $error]) {
            $name = 'rj' . $i++;
            $db->insert($name, $stored);
            $this->assertSame(['n' => 0, 'error' => $error], $db->update($name, [[], $ops]), $label);
            $this->assertSame([self::withKey($stored, 0)], $db->find($name, 0), $label);
            $this->assertSame(['n' => 0, 'error' => $error], $db->query($name)->modify($ops), "query $label");
            try {
                $db->query($name)->findOneAndUpdate($ops);
                $this->fail("$label: findOneAndUpdate() didn't throw");
            } catch (\RuntimeException $e) {
                $this->assertSame(\noneDB::WRITE_REJECTED, $e->getCode(), $label);
                $this->assertSame("noneDB: $error", $e->getMessage(), $label);
            }
            $this->assertSame([self::withKey($stored, 0)], $db->find($name, 0), $label);
        }
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function invalidOperatorsAreRefusedBeforeAnythingIsRead(array $config): void
    {
        $db = $this->db($config);
        $db->insert('inv', [['a' => 1, 'l' => [1]], ['a' => 2]]);
        $before = $db->find('inv', 0);
        $last = $db->getDurability()['lastOperation'];
        foreach (self::invalid() as $label => [$ops, $error]) {
            $this->assertSame(['n' => 0, 'error' => $error], $db->update('inv', [[], $ops]), $label);
            $this->assertSame(['n' => 0, 'error' => $error], $db->query('inv')->modify($ops), "query $label");
            try {
                $db->query('inv')->findOneAndUpdate($ops);
                $this->fail("$label: findOneAndUpdate() didn't throw");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame("noneDB: $error", $e->getMessage(), $label);
            }
        }
        $this->assertSame(['n' => 0, 'error' => 'Please check your update parameters'], $db->update('inv', [['a' => 1]]));
        $this->assertSame(['n' => 0, 'error' => 'Please check your update parameters'], $db->update('inv', 'x'));
        $this->assertSame($before, $db->find('inv', 0));
        $this->assertSame($last, $db->getDurability()['lastOperation'], 'refused before any write: no operation');
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aRejectionInALaterSegmentUndoesTheEarlierOnes(array $config): void
    {
        $db = $this->db($config);
        $db->insert('rb', [['v' => 1], ['v' => 2], ['v' => 3], ['v' => 4], ['v' => 'x'], ['v' => 6]]);
        $before = $db->find('rb', 0);
        $this->assertSame(['n' => 0, 'error' => "inc: 'v' of record 4 is not a number"], $db->update('rb', [[], ['inc' => ['v' => 1]]]));
        $last = $db->getDurability()['lastOperation'];
        if ($config['shardingEnabled']) {
            // Shards 0 and 1 (keys 0-3) were written before record 4 (shard 2) refused: undone
            $this->assertSame(['update', 'rolled_back', "inc: 'v' of record 4 is not a number"], [$last['op'], $last['outcome'], $last['reason']]);
        } else {
            // One segment: refused before its first write, no operation
            $this->assertSame(['insert', 'committed'], [$last['op'], $last['outcome']]);
        }
        $this->assertSame($before, $db->find('rb', 0));
        $this->assertSame(['n' => 5], $db->update('rb', [['v' => ['$ne' => 'x']], ['inc' => ['v' => 1]]]));
        $this->assertSame([2, 3, 4, 5, 'x', 7], array_column($db->find('rb', 0), 'v'));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aRejectionInsideAnotherWriteUndoesThatWrite(array $config): void
    {
        // A value's jsonSerialize() runs while the record is encoded, inside the write: an update of the same database
        // it makes there is part of that write, and its refusal undoes the whole of it
        $db = $this->db($config);
        $db->insert('nest', [['s' => 'text', 'x' => 0], ['s' => 'other', 'x' => 0]]);
        $before = $db->find('nest', 0);
        $value = new class ($db) implements \JsonSerializable {
            private $db;
            public $inner = [];
            public function __construct(\noneDB $db)
            {
                $this->db = $db;
            }
            public function jsonSerialize(): mixed
            {
                $this->inner[] = $this->db->update('nest', [['s' => 'text'], ['inc' => ['s' => 1]]]);
                return 'set';
            }
        };
        $this->assertSame(['n' => 0, 'error' => "inc: 's' of record 0 is not a number"], $db->update('nest', [['s' => 'other'], ['set' => ['x' => $value]]]));
        $this->assertSame($before, $db->find('nest', 0));
        // Checked before the lock (the outermost update of the database then): its refusal came back as a result
        $this->assertSame(['n' => 0, 'error' => "inc: 's' of record 0 is not a number"], $value->inner[0]);
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function theRecordReturnedAfterOperatorsKeepsKeyLast(array $config): void
    {
        $db = $this->db($config);
        $db->insert('kl', [['a' => 1], ['a' => 2]]);
        // Fields the operators add come after "key" in the record they work on; "key" stays last, as stored
        $after = $db->query('kl')->where(['key' => 1])->findOneAndUpdate(['inc' => ['n' => 1]], ['return' => 'after']);
        $this->assertSame(['a' => 2, 'n' => 1, 'key' => 1], $after);
        $this->assertSame([['a' => 2, 'n' => 1, 'key' => 1]], $db->find('kl', ['key' => 1]));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function onlyRecordsThatChangeAreWritten(array $config): void
    {
        $db = $this->db($config);
        $db->insert('ch', [['a' => 1, 'b' => 1], ['a' => 1, 'b' => 2], ['a' => 2, 'b' => 1]]);
        $this->assertSame('insert', $db->getDurability()['lastOperation']['op']);
        // Matching records whose values are already those: nothing written, no operation
        $this->assertSame(['n' => 2], $db->update('ch', [['a' => 1], ['set' => ['a' => 1]]]));
        $this->assertSame(['n' => 2], $db->update('ch', [['a' => 1], ['max' => ['b' => 0]]]));
        $this->assertSame('insert', $db->getDurability()['lastOperation']['op']);
        // One of the two changes
        $this->assertSame(['n' => 2], $db->update('ch', [['a' => 1], ['max' => ['b' => 2]]]));
        $this->assertSame('update', $db->getDurability()['lastOperation']['op']);
        $this->assertSame([2, 2, 1], array_column($db->find('ch', 0), 'b'));
        // A type change is a change
        $this->assertSame(['n' => 1], $db->update('ch', [['a' => 2], ['set' => ['b' => 1.0]]]));
        $this->assertSame(1.0, $db->find('ch', ['a' => 2])[0]['b']);
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function insertReturnsTheNewKeys(array $config): void
    {
        $db = $this->db($config);
        $this->assertSame(['n' => 3, 'keys' => [0, 1, 2]], $db->insert('k', [['a' => 1], ['a' => 2], ['a' => 3]]));
        $this->assertSame(['n' => 1, 'keys' => [3]], $db->insert('k', ['a' => 4]));
        $db->delete('k', ['a' => 4]);
        $this->assertSame(['n' => 2, 'keys' => [4, 5]], $db->insert('k', [['a' => 5], ['a' => 6]]), 'keys are never reused');
        $this->assertSame([0, 1, 2, 4, 5], array_column($db->find('k', 0), 'key'));
        // Through the write buffer the keys are given at the flush
        $buffered = $this->db($config + ['bufferEnabled' => true]);
        $this->assertSame(['n' => 2], $buffered->insert('kb', [['a' => 1], ['a' => 2]]));
        $this->assertSame([0, 1], array_column($buffered->find('kb', 0), 'key'));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function incrementAndDecrement(array $config): void
    {
        $db = $this->db($config);
        $db->insert('n', [['g' => 'a', 'v' => 1], ['g' => 'a', 'v' => 2.5], ['g' => 'b', 'v' => 3], ['g' => 'b']]);
        $this->assertSame(['n' => 2], $db->increment('n', ['g' => 'a'], 'v'));
        $this->assertSame(['n' => 2], $db->decrement('n', ['g' => 'b'], 'v', 4));
        $this->assertSame(['n' => 4], $db->query('n')->increment('v', 0.5));
        $this->assertSame(['n' => 2], $db->query('n')->where(['g' => 'a'])->decrement('v', 2));
        // 1+1+0.5-2, 2.5+1+0.5-2, 3-4+0.5, -4+0.5
        $this->assertSame([0.5, 2.0, -0.5, -3.5], array_column($db->find('n', 0), 'v'));
        $this->assertSame('update', $db->getDurability()['lastOperation']['op']);
        $this->assertSame(['n' => 0, 'error' => "inc needs a finite number for 'v'"], $db->decrement('n', [], 'v', PHP_INT_MIN));
        $this->assertSame(['n' => 0, 'error' => "inc needs a finite number for 'v'"], $db->query('n')->decrement('v', PHP_INT_MIN));
        $this->assertSame(['n' => 0, 'error' => "inc needs a finite number for 'v'"], $db->increment('n', [], 'v', '1'));
        $this->assertSame(['n' => 0, 'error' => 'Please check your update parameters'], $db->increment('n', 0, 'v'));
        $this->assertSame(['n' => 0, 'error' => 'Please check your update parameters'], $db->increment('n', [], ['v']));
        $this->assertSame(['n' => 0], $db->increment('n', ['g' => 'none'], 'v'));
        $this->assertSame(['n' => 0], $db->increment('ghost', [], 'v'));
        $this->assertSame([0.5, 2.0, -0.5, -3.5], array_column($db->find('n', 0), 'v'));
    }
}
