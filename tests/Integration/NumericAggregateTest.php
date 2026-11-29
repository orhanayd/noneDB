<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * Numbers of sum(), avg() and having() (v4.1 SPEC §7): ints exact while they fit, floats compensated
 * (Neumaier), the facade and the query builder alike, single and sharded layouts. Expected values are the
 * exact sums of the stored numbers, correctly rounded where they are floats.
 */
class NumericAggregateTest extends RegressionTestCase
{
    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 3]],
        ];
    }

    /** Database "nums" (or $name) holding one record per value: ['i' => position, 'g' => 'all', 'v' => value] */
    private function store(array $config, array $values, string $name = 'nums'): \noneDB
    {
        $db = $this->db($config);
        $records = [];
        foreach ($values as $i => $value) {
            $records[] = ['i' => $i, 'g' => 'all', 'v' => $value];
        }
        $db->insert($name, $records);
        if (($config['shardingEnabled'] ?? false) && count($values) > 3) {
            $this->assertGreaterThan(1, $db->getShardInfo($name)['shards'], 'spread over shards');
        }
        return $db;
    }

    private function assertSum($expected, \noneDB $db, string $label, string $name = 'nums'): void
    {
        $this->assertSame($expected, $db->sum($name, 'v'), "noneDB::sum $label");
        $this->assertSame($expected, $db->query($name)->sum('v'), "query sum $label");
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function floatsAreAddedWithoutLosingTheLowBits(array $config): void
    {
        // Ten times the double nearest 0.1: exactly 1.0000000000000000555..., nearest double 1.0
        $db = $this->store($config, array_fill(0, 10, 0.1));
        $this->assertSum(1.0, $db, 'ten 0.1');
        $this->assertSame(0.1, $db->avg('nums', 'v'));
        $this->assertSame(0.1, $db->query('nums')->avg('v'));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aLargeValueCancelledLaterKeepsTheSmallOnes(array $config): void
    {
        foreach ([[1e16, 1.0, -1e16], [1.0, 1e16, -1e16], [1e16, -1e16, 1.0]] as $i => $order) {
            $db = $this->store($config, $order, "order$i");
            $this->assertSum(1.0, $db, json_encode($order), "order$i");
        }
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function intsStayExactInts(array $config): void
    {
        $db = $this->store($config, [9007199254740993], 'big');
        $this->assertSum(9007199254740993, $db, 'above 2^53', 'big');
        $db = $this->store($config, [1, 2, 3, -4]);
        $this->assertSum(2, $db, 'small ints');
        $this->assertSame(0.5, $db->avg('nums', 'v'));
        $this->assertSame(0.5, $db->query('nums')->avg('v'));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function anIntOverflowGivesAFloat(array $config): void
    {
        // PHP_INT_MAX + 1 = 2^63: a float (no int holds it)
        $db = $this->store($config, [PHP_INT_MAX, 1]);
        $this->assertSum(9.2233720368547758E18, $db, 'overflow');
    }

    /**
     * @test
     */
    public function theIntsAddedAfterAnOverflowAreNotLost(): void
    {
        // PHP_INT_MAX then 2048 ones: exactly 2^63 + 2047, nearest double 2^63 + 2048. Adding the ones one by one to
        // a float 2^63 would lose every one of them (2^63 + 1 rounds back to 2^63).
        foreach ([['shardingEnabled' => false], ['shardingEnabled' => true, 'shardSize' => 1000]] as $i => $config) {
            $db = $this->store($config, array_merge([PHP_INT_MAX], array_fill(0, 2048, 1)), "after$i");
            $this->assertSum(9223372036854777856.0, $db, "overflow then ones $i", "after$i");
        }
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aFloatAmongIntsMakesTheSumAFloat(array $config): void
    {
        $db = $this->store($config, [1, 2, 0.5]);
        $this->assertSum(3.5, $db, 'mixed');
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function onlyFiniteNumbersCount(array $config): void
    {
        // Numeric strings count by their number; "1e400" is INF: not a number; booleans, null, arrays and other
        // strings are left out
        $db = $this->store($config, ['5', ' 7', '1e400', 'abc', true, null, [1], '2.5']);
        $this->assertSum(14.5, $db, 'strings');
        $this->assertSame(14.5 / 3, $db->avg('nums', 'v'));
        $this->assertSame(14.5 / 3, $db->query('nums')->avg('v'));
        $db = $this->store($config, ['5', ' 7'], 'intstrings');
        $this->assertSum(12, $db, 'int strings', 'intstrings');
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function avgIsAlwaysAFloat(array $config): void
    {
        $db = $this->store($config, [2, 4]);
        $this->assertSame(3.0, $db->avg('nums', 'v'));
        $this->assertSame(3.0, $db->query('nums')->avg('v'));
        $this->assertSame(3.0, $db->avg('nums', 'v', ['g' => 'all']));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function nothingToAddIsZero(array $config): void
    {
        $db = $this->store($config, ['abc', null]);
        $this->assertSum(0, $db, 'no number');
        $this->assertSame(0, $db->sum('nums', 'missing'));
        $this->assertSame(0, $db->query('nums')->where(['g' => 'none'])->sum('v'));
        $this->assertSame(0.0, $db->avg('nums', 'v'));
        $this->assertSame(0.0, $db->query('nums')->avg('v'));
        $this->assertSame(0.0, $db->avg('ghost', 'v'));
        $this->assertSame(0, $db->sum('ghost', 'v'));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function havingUsesTheSameAggregates(array $config): void
    {
        $db = $this->db($config);
        $records = [];
        foreach (array_fill(0, 10, 0.1) as $v) {
            $records[] = ['g' => 'tenths', 'v' => $v];
        }
        $records[] = ['g' => 'mixed', 'v' => 5];
        $records[] = ['g' => 'mixed', 'v' => 'x'];
        $records[] = ['g' => 'mixed', 'v' => null];
        $db->insert('nums', $records);
        $groups = function (string $aggregate, string $op, $value) use ($db): array {
            return array_column($db->query('nums')->groupBy('g')->having($aggregate, $op, $value)->get(), '_group');
        };
        // The compensated sum of ten 0.1 is 1.0 exactly
        $this->assertSame(['tenths'], $groups('sum:v', '=', 1.0));
        $this->assertSame(['tenths'], $groups('avg:v', '=', 0.1));
        // min/max take the numbers of the group too: "x" and null are left out
        $this->assertSame(['mixed'], $groups('max:v', '=', 5));
        $this->assertSame(['mixed'], $groups('min:v', '=', 5));
        $this->assertSame([], $groups('max:v', '=', 'x'));
        $this->assertSame(['tenths'], $groups('max:v', '<', 1));
        $this->assertSame(['tenths', 'mixed'], $groups('count', '>', 2));
    }
}
