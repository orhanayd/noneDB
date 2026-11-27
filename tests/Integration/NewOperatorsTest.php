<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * $all, $size, $elemMatch, $type, $mod, $not (v4.1 SPEC §2), in the facade and the query builder, single and sharded,
 * with and without a field index. Expected keys worked out by hand from the six records below.
 */
class NewOperatorsTest extends RegressionTestCase
{
    /** @return array[] the records; the PHP value [] stands for both {} and [] (JSON {} decodes to []) */
    private static function records(): array
    {
        return [
            ['tags' => ['a', 'b', 'c'], 'n' => 7, 'items' => [['p' => 5, 'q' => 1], ['p' => 20, 'q' => 2]], 'v' => 's', 'f' => 1.5],
            ['tags' => ['a'], 'n' => -7, 'items' => [['p' => 1]], 'v' => 1, 'f' => 2],
            ['tags' => [], 'n' => 8.9, 'items' => [], 'v' => true, 'f' => null],
            ['tags' => 'a', 'n' => '7', 'v' => [1], 'f' => []],
            ['n' => PHP_INT_MIN, 'v' => ['k' => 1], 'f' => new \stdClass()],
            ['x' => 1],
        ];
    }

    /** @return array<string, array{0: array, 1: bool}> */
    public static function setups(): array
    {
        return [
            'single' => [['shardingEnabled' => false], false],
            'sharded indexed' => [['shardingEnabled' => true, 'shardSize' => 2], true],
        ];
    }

    public static function filters(): array
    {
        return [
            'all of two' => [['tags' => ['$all' => ['a', 'b']]], [0]],
            'all of one' => [['tags' => ['$all' => ['a']]], [0, 1]],
            'all of none matches nothing' => [['tags' => ['$all' => []]], []],
            'size 1' => [['tags' => ['$size' => 1]], [1]],
            'size 0' => [['tags' => ['$size' => 0]], [2]],
            'size 3' => [['tags' => ['$size' => 3]], [0]],
            'elemMatch of a filter' => [['items' => ['$elemMatch' => ['p' => ['$gt' => 10]]]], [0]],
            'elemMatch of a plain filter' => [['items' => ['$elemMatch' => ['p' => 1]]], [1]],
            'elemMatch of two conditions on one element' => [['items' => ['$elemMatch' => ['p' => 5, 'q' => 2]]], []],
            'elemMatch of operators' => [['tags' => ['$elemMatch' => ['$in' => ['b', 'z']]]], [0]],
            'elemMatch eq' => [['tags' => ['$elemMatch' => ['$eq' => 'a']]], [0, 1]],
            'type string' => [['v' => ['$type' => 'string']], [0]],
            'type int' => [['v' => ['$type' => 'int']], [1]],
            'type bool' => [['v' => ['$type' => 'bool']], [2]],
            'type array' => [['v' => ['$type' => 'array']], [3]],
            'type object' => [['v' => ['$type' => 'object']], [4]],
            'type list' => [['v' => ['$type' => ['int', 'bool']]], [1, 2]],
            'type number' => [['n' => ['$type' => 'number']], [0, 1, 2, 4]],
            'type float' => [['n' => ['$type' => 'float']], [2]],
            'type null' => [['f' => ['$type' => 'null']], [2]],
            'an empty array is an object' => [['f' => ['$type' => 'object']], [3, 4]],
            'an empty array is an array' => [['f' => ['$type' => 'array']], [3, 4]],
            'mod' => [['n' => ['$mod' => [2, 1]]], [0]],
            'mod negative' => [['n' => ['$mod' => [2, -1]]], [1]],
            'mod by -1' => [['n' => ['$mod' => [-1, 0]]], [0, 1, 2, 4]],
            'not' => [['n' => ['$not' => ['$gt' => 0]]], [1, 4, 5]],
            'not of two' => [['n' => ['$not' => ['$gte' => -7, '$lte' => 7]]], [2, 4, 5]],
            'not in' => [['v' => ['$not' => ['$in' => ['s', 1]]]], [2, 3, 4, 5]],
        ];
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
    public function theOperatorsMatchAsSpecified(array $config, bool $indexed): void
    {
        $db = $this->db($config);
        $db->insert('o', self::records());
        if ($indexed) {
            $db->createFieldIndex('o', 'n');
            $db->createFieldIndex('o', 'v');
        }
        foreach (self::filters() as $label => [$filter, $keys]) {
            $this->assertSame($keys, self::keys($db->find('o', $filter)), "find $label");
            $this->assertSame($keys, self::keys($db->query('o')->where($filter)->get()), "query $label");
            $this->assertSame(count($keys), $db->count('o', $filter), "count $label");
        }
        // With other conditions, in $or
        $this->assertSame([0, 1], self::keys($db->find('o', ['$or' => [['tags' => ['$size' => 3]], ['n' => ['$mod' => [2, -1]]]]])));
        $this->assertSame([1], self::keys($db->find('o', ['tags' => ['$all' => ['a']], 'n' => ['$not' => ['$gt' => 0]]])));
    }

    /**
     * @test
     */
    public function invalidOperandsThrow(): void
    {
        $db = $this->db();
        $db->insert('o', self::records());
        $invalid = [
            ['tags' => ['$all' => 'a']],
            ['tags' => ['$size' => -1]],
            ['tags' => ['$size' => '1']],
            ['tags' => ['$size' => 1.0]],
            ['items' => ['$elemMatch' => []]],
            ['items' => ['$elemMatch' => 'x']],
            ['items' => ['$elemMatch' => ['$bad' => 1]]],
            ['v' => ['$type' => 'integer']],
            ['v' => ['$type' => []]],
            ['v' => ['$type' => 5]],
            ['n' => ['$mod' => [0, 0]]],
            ['n' => ['$mod' => [2]]],
            ['n' => ['$mod' => [2.5, 1]]],
            ['n' => ['$mod' => [2, '1']]],
            ['n' => ['$mod' => ['d' => 2, 'r' => 1]]],
            ['n' => ['$not' => 5]],
            ['n' => ['$not' => ['x' => 1]]],
            ['n' => ['$not' => []]],
            ['n' => ['$not' => ['$bad' => 1]]],
        ];
        foreach ($invalid as $i => $filter) {
            foreach (['find' => function ($f) use ($db) {
                return $db->find('o', $f);
            }, 'query' => function ($f) use ($db) {
                return $db->query('o')->where($f)->get();
            }] as $call => $fn) {
                try {
                    $fn($filter);
                    $this->fail("$call #$i " . json_encode($filter) . ': accepted');
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringStartsWith('noneDB: ', $e->getMessage(), "$call #$i");
                }
            }
        }
    }
}
