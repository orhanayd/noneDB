<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * The query builder's aggregate() (v4.1 SPEC §7): several aggregates in one pass, per group with groupBy(), having()
 * on the groups, sort/offset/limit on the rows. Expected rows worked out by hand from the six orders below.
 */
class AggregateTest extends RegressionTestCase
{
    private const ORDERS = [
        ['city' => 'Ist', 'amount' => 10, 'qty' => 1],
        ['city' => 'Ank', 'amount' => 5.5, 'qty' => 2],
        ['city' => 'Ist', 'amount' => 20, 'qty' => 3],
        ['city' => 'Izm', 'qty' => 1],
        ['city' => 'Ist', 'amount' => '2', 'qty' => 1],
        ['amount' => 7],
    ];

    private const SPEC = ['n' => 'count', 'total' => 'sum:amount', 'avg' => 'avg:amount', 'lo' => 'min:amount', 'hi' => 'max:amount'];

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
    public function oneRowOverTheRecords(array $config): void
    {
        $db = $this->db($config);
        $db->insert('o', self::ORDERS);
        // Numbers: 10, 5.5, 20, "2" (2), 7: sum 44.5, 5 of them; min/max over the numbers
        $this->assertSame([['n' => 6, 'total' => 44.5, 'avg' => 44.5 / 5, 'lo' => 2, 'hi' => 20]], $db->query('o')->aggregate(self::SPEC));
        $this->assertSame([['n' => 2, 'total' => 15.5]], $db->query('o')->limit(2)->aggregate(['n' => 'count', 'total' => 'sum:amount']));
        $this->assertSame([['n' => 3, 'q' => 5]], $db->query('o')->where(['city' => 'Ist'])->aggregate(['n' => 'count', 'q' => 'sum:qty']));
        $this->assertSame([['n' => 0, 'total' => 0, 'avg' => 0.0, 'lo' => null, 'hi' => null]], $db->query('o')->where(['city' => 'x'])->aggregate(self::SPEC));
        $this->assertSame([['n' => 0, 'total' => 0, 'avg' => 0.0, 'lo' => null, 'hi' => null]], $db->query('ghost')->aggregate(self::SPEC));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function oneRowPerGroup(array $config): void
    {
        $db = $this->db($config);
        $db->insert('o', self::ORDERS);
        $ist = ['city' => 'Ist', 'n' => 3, 'total' => 32, 'avg' => 32 / 3, 'lo' => 2, 'hi' => 20];
        $ank = ['city' => 'Ank', 'n' => 1, 'total' => 5.5, 'avg' => 5.5, 'lo' => 5.5, 'hi' => 5.5];
        $izm = ['city' => 'Izm', 'n' => 1, 'total' => 0, 'avg' => 0.0, 'lo' => null, 'hi' => null];
        $none = ['city' => null, 'n' => 1, 'total' => 7, 'avg' => 7.0, 'lo' => 7, 'hi' => 7];
        $g = function () use ($db) {
            return $db->query('o')->groupBy('city');
        };
        $this->assertSame([$ist, $ank, $izm, $none], $g()->aggregate(self::SPEC), 'groups in first-seen order');
        $this->assertSame([$ist, $none], $g()->having('sum:amount', '>', 6)->aggregate(self::SPEC));
        // A group whose max is none (Izm: no amount) fails every having() on it
        $this->assertSame([$ist, $ank, $none], $g()->having('max:amount', '>=', 0)->aggregate(self::SPEC));
        $this->assertSame([$ist, $none, $ank, $izm], $g()->sort('total', 'desc')->aggregate(self::SPEC));
        $this->assertSame([$ank, $izm], $g()->offset(1)->limit(2)->aggregate(self::SPEC));
        $this->assertSame([['city' => 'Ist', 'n' => 2], ['city' => 'Izm', 'n' => 1]], $db->query('o')->where(['qty' => 1])->groupBy('city')->aggregate(['n' => 'count']));
        // Groups as get() makes them: typed, -0.0 and 0.0 one group, the int 0 another
        $db->insert('z', [['g' => -0.0], ['g' => 0.0], ['g' => 0], ['g' => '0']]);
        $zeros = $db->query('z')->groupBy('g')->aggregate(['n' => 'count']);
        $this->assertSame([['g' => -0.0, 'n' => 2], ['g' => 0, 'n' => 1], ['g' => '0', 'n' => 1]], $zeros);
        $this->assertIsFloat($zeros[0]['g']);
        // The same groups as get()
        $this->assertSame(array_column($g()->get(), '_group'), array_column($g()->aggregate(['n' => 'count']), 'city'));
        $this->assertSame(array_column($g()->get(), '_count'), array_column($g()->aggregate(['n' => 'count']), 'n'));
    }

    /**
     * @test
     */
    public function anInvalidSpecThrows(): void
    {
        $db = $this->db();
        $db->insert('o', self::ORDERS);
        foreach ([[], ['x' => 'median:a'], ['x' => 'sum:'], ['x' => 'sum'], [0 => 'count'], ['' => 'count'], ['x' => 5]] as $i => $spec) {
            try {
                $db->query('o')->aggregate($spec);
                $this->fail("spec #$i accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('noneDB: ', $e->getMessage(), "spec #$i");
            }
        }
        try {
            $db->query('o')->groupBy('city')->aggregate(['city' => 'count']);
            $this->fail('a name of the group field');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("'city'", $e->getMessage());
        }
    }
}
