<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * Filters of the facade (v4.1 SPEC §2): the query builder's operators, $or/$and/$nor, operators on "key",
 * in find(), count(), sum(), first(), last(), exists(), between(), update() and delete(); single and sharded
 * layouts, with and without field indexes. The expected keys are worked out by hand from the six records below.
 */
class FacadeOperatorsTest extends RegressionTestCase
{
    private const RECORDS = [
        ['name' => 'Ali', 'age' => 25, 'city' => 'Ist', 'tags' => ['a', 'b']],
        ['name' => 'Ayse', 'age' => 31, 'city' => 'Ank', 'tags' => ['b']],
        ['name' => 'Can', 'age' => 40, 'city' => 'Ist'],
        ['name' => 'Deniz', 'age' => '35', 'city' => 'Izm', 'tags' => []],
        ['name' => 'Ece', 'city' => 'Ank', 'ref' => ['$ref' => 'x']],
        ['name' => 'Fatih', 'age' => 28, 'city' => 'Ist', '$tag' => 1],
    ];

    /** @return array<string, array{0: array, 1: bool}> */
    public static function setups(): array
    {
        return [
            'single' => [['shardingEnabled' => false], false],
            'single indexed' => [['shardingEnabled' => false], true],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 2], false],
            'sharded indexed' => [['shardingEnabled' => true, 'shardSize' => 2], true],
        ];
    }

    /** filter => keys of the matching records, in key order */
    public static function filters(): array
    {
        return [
            'gt' => [['age' => ['$gt' => 30]], [1, 2, 3]],
            'range' => [['age' => ['$gte' => 28, '$lt' => 40]], [1, 3, 5]],
            'in' => [['city' => ['$in' => ['Ist', 'Izm']]], [0, 2, 3, 5]],
            'ne matches a missing field' => [['age' => ['$ne' => 25]], [1, 2, 3, 4, 5]],
            'exists false' => [['age' => ['$exists' => false]], [4]],
            'regex' => [['name' => ['$regex' => '^a']], [0, 1]],
            'like' => [['name' => ['$like' => 'e$']], [1, 4]],
            'contains' => [['tags' => ['$contains' => 'b']], [0, 1]],
            'or' => [['$or' => [['city' => 'Ank'], ['age' => ['$lt' => 26]]]], [0, 1, 4]],
            'and' => [['$and' => [['city' => 'Ist'], ['age' => ['$gt' => 26]]]], [2, 5]],
            'nor' => [['$nor' => [['city' => 'Ist'], ['city' => 'Ank']]], [3]],
            'field and or' => [['city' => 'Ist', '$or' => [['age' => 25], ['age' => 40]]], [0, 2]],
            'nested' => [['$or' => [['$and' => [['city' => 'Ist'], ['age' => ['$gte' => 40]]]], ['name' => 'Deniz']]], [2, 3]],
            'key gt' => [['key' => ['$gt' => 3]], [4, 5]],
            'key in' => [['key' => ['$in' => [5, 1]]], [1, 5]],
            'key in or' => [['$or' => [['key' => 0], ['name' => 'Can']]], [0, 2]],
            'dollar field' => [['$tag' => 1], [5]],
            'eq of an array with $ keys' => [['ref' => ['$eq' => ['$ref' => 'x']]], [4]],
            'plain array' => [['tags' => ['b']], [1]],
        ];
    }

    private function load(array $config, bool $indexed): \noneDB
    {
        $db = $this->db($config);
        $this->assertSame(6, $db->insert('ops', self::RECORDS)['n']);
        if ($indexed) {
            $db->createFieldIndex('ops', 'city');
            $db->createFieldIndex('ops', 'age');
            $db->createFieldIndex('ops', 'name');
        }
        if ($config['shardingEnabled']) {
            $this->assertSame(3, $db->getShardInfo('ops')['shards']);
        }
        return $db;
    }

    private static function keys($records): array
    {
        return array_map(function ($r) {
            return $r['key'];
        }, array_values($records));
    }

    /**
     * @test
     * @dataProvider setups
     */
    public function readsTakeOperators(array $config, bool $indexed): void
    {
        $db = $this->load($config, $indexed);
        foreach (self::filters() as $label => [$filter, $keys]) {
            $this->assertSame($keys, self::keys($db->find('ops', $filter)), "find $label");
            $this->assertSame(count($keys), $db->count('ops', $filter), "count $label");
            $this->assertSame($keys, self::keys($db->query('ops')->where($filter)->get()), "query $label");
            $this->assertSame($keys !== [], $db->exists('ops', $filter), "exists $label");
            $first = $db->first('ops', $filter);
            $last = $db->last('ops', $filter);
            $this->assertSame($keys === [] ? null : $keys[0], $first['key'] ?? null, "first $label");
            $this->assertSame($keys === [] ? null : $keys[count($keys) - 1], $last['key'] ?? null, "last $label");
        }
        // Aggregates of the "or" filter: records 0, 1, 4 (ages 25, 31, none)
        $or = ['$or' => [['city' => 'Ank'], ['age' => ['$lt' => 26]]]];
        $this->assertSame(56, $db->sum('ops', 'age', $or));
        $this->assertSame(28.0, $db->avg('ops', 'age', $or));
        $this->assertSame(25, $db->min('ops', 'age', $or));
        $this->assertSame(31, $db->max('ops', 'age', $or));
        // between() with an operator filter: Ist/Izm records with age in [26, 35]: 3 ("35"), 5 (28)
        $this->assertSame([3, 5], self::keys($db->between('ops', 'age', 26, 35, ['city' => ['$in' => ['Ist', 'Izm']]])));
        // A plain key list keeps its order
        $this->assertSame([5, 1], self::keys($db->find('ops', ['key' => [5, 1]])));
        $this->assertSame([1], self::keys($db->find('ops', ['key' => [5, 1], 'age' => ['$gt' => 30]])));
    }

    /**
     * @test
     * @dataProvider setups
     */
    public function writesTakeOperators(array $config, bool $indexed): void
    {
        $db = $this->load($config, $indexed);
        $this->assertSame(['n' => 3], $db->update('ops', [['age' => ['$gte' => 31]], ['set' => ['senior' => true]]]));
        $this->assertSame([1, 2, 3], self::keys($db->find('ops', ['senior' => true])));
        $this->assertSame(['n' => 2], $db->delete('ops', ['$or' => [['city' => 'Izm'], ['age' => ['$exists' => false]]]]));
        $this->assertSame([0, 1, 2, 5], self::keys($db->find('ops', 0)));
        $this->assertSame(['n' => 1], $db->delete('ops', ['key' => ['$gte' => 5]]));
        $this->assertSame([0, 1, 2], self::keys($db->find('ops', 0)));
    }

    /**
     * @test
     * @dataProvider setups
     */
    public function invalidFiltersThrowAndChangeNothing(array $config, bool $indexed): void
    {
        $db = $this->load($config, $indexed);
        $before = $db->find('ops', 0);
        $invalid = [
            'unknown operator' => ['ref' => ['$ref' => 'x']],
            'mixed keys' => ['age' => ['$gt' => 1, 'x' => 2]],
            'or of a string' => ['$or' => 'x'],
            'empty or' => ['$or' => []],
            'or of a non-filter' => ['$or' => [['city' => 'Ist'], 'x']],
            'and of a map' => ['$and' => ['a' => ['city' => 'Ist']]],
            'in without an array' => ['city' => ['$in' => 'Ist']],
        ];
        $calls = [
            'find' => function ($f) use ($db) {
                return $db->find('ops', $f);
            },
            'count' => function ($f) use ($db) {
                return $db->count('ops', $f);
            },
            'sum' => function ($f) use ($db) {
                return $db->sum('ops', 'age', $f);
            },
            'first' => function ($f) use ($db) {
                return $db->first('ops', $f);
            },
            'exists' => function ($f) use ($db) {
                return $db->exists('ops', $f);
            },
            'update' => function ($f) use ($db) {
                return $db->update('ops', [$f, ['set' => ['x' => 1]]]);
            },
            'delete' => function ($f) use ($db) {
                return $db->delete('ops', $f);
            },
        ];
        foreach ($invalid as $label => $filter) {
            foreach ($calls as $call => $fn) {
                try {
                    $fn($filter);
                    $this->fail("$call, $label: no exception");
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringStartsWith('noneDB: ', $e->getMessage(), "$call, $label");
                }
            }
        }
        $this->assertSame($before, $db->find('ops', 0), 'nothing changed');
    }
}
