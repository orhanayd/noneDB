<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * The lookup a unique rule makes for a value that comes in (`Rules\Unique::holders()`): the shards the global field
 * index allows, each through its field index. What the lines since the last checkpoint cost it is in TailParseTest.
 */
class UniqueLookupTest extends RegressionTestCase
{
    /**
     * @test A global index may name a shard that is no longer there (its entries are dropped when a shard is, but a
     * file of before a crash may come back): the value it is said to hold is free, and nothing is made for that shard
     */
    public function aValueOnlyAShardThatIsGoneIsSaidToHoldIsFree(): void
    {
        $this->withoutCacheCheck('puts a holder into a global index that is no shard');
        $config = ['shardingEnabled' => true, 'shardSize' => 10, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['u' => "u$i"];
        }, range(0, 24)));
        $this->assertSame(['ok' => true], $db->setRules('t', ['unique' => ['u']]));
        $gfx = $this->dbPath('t', 'gfx', 'u');
        $gen = $this->dbPath('t', 'gen');
        try {
            \noneDB::clearStaticCache();
            Testing::set('sapi', 'fpm-fcgi'); // the filters of the file answer (a command line process makes an exact map)
            $db = $this->db($config);
            $this->assertSame([7], array_column($db->find('t', ['u' => 'u7']), 'key'));
            $this->assertSame([8], array_column($db->find('t', ['u' => 'u8']), 'key'));
            $cache = Testing::get('staticFieldIndexCache');
            $this->assertArrayHasKey('body', (array)($cache[$gfx] ?? null), 'precondition: the filters are held from the second operation');
            $cache[$gfx]['cols'][5] = $this->shardFilterOfIds([$this->bucketIdOf('free')], $cache[$gfx]['bits']);
            Testing::set('staticFieldIndexCache', $cache);
            unset($cache);
            $this->assertSame([5], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['u' => 'free'], true), 'precondition: the index names shard 5');
            $this->assertSame(['s0.jsonl', 's1.jsonl', 's2.jsonl'], array_map('basename', glob($gen . 'segments/*.jsonl')), 'precondition: no shard 5');

            $index = sha1_file($gfx);
            $built = Testing::get('indexStats');
            $this->assertSame(['n' => 1, 'keys' => [25]], $db->insert('t', ['u' => 'free']));
            $this->assertSame([], glob($gen . '*/s5.*'), 'nothing is made for a shard that is not there');
            // nor is it looked into: no index is built for it, and the global index is not written for its sake
            $this->assertSame($built['bodiesBuilt'], Testing::get('indexStats')['bodiesBuilt']);
            $this->assertSame($built['filtersBuilt'], Testing::get('indexStats')['filtersBuilt']);
            $this->assertSame($index, sha1_file($gfx));
            $this->assertSame(['n' => 0, 'error' => "unique: 'u' already holds \"free\""], $db->insert('t', ['u' => 'free']));
            $this->assertSame([25], array_column($db->find('t', ['u' => 'free']), 'key'));
            $this->assertSame([], glob($gen . '*/s5.*'));
        } finally {
            Testing::set('sapi', null);
        }
        \noneDB::clearStaticCache();
        $this->assertTrue($this->db($config)->checkIntegrity('t')['ok']);
    }
}
