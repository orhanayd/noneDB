<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * Field paths (v4.1 SPEC §1; STORAGE_FORMAT §6.5 v 2): a name with "." reads nested values wherever a field is read
 * — filters of the facade and the query builder, sort, select/except, distinct, groupBy/having, aggregates, joins,
 * field indexes, unique and TTL rules — and a top-level key of that exact name wins. Expected keys and values are
 * worked out by hand from the five records below.
 */
class DotNotationTest extends RegressionTestCase
{
    private const PEOPLE = [
        ['name' => 'A', 'address' => ['city' => 'Ist', 'zip' => 34], 'stats' => ['age' => 30], 'tags' => ['x', 'y']],
        ['name' => 'B', 'address' => ['city' => 'Ank'], 'stats' => ['age' => 25], 'tags' => ['y']],
        ['name' => 'C', 'address.city' => 'Izm', 'address' => ['city' => 'Ist']], // the literal key wins
        ['name' => 'D', 'address' => 'none'],                                      // a scalar on the way: not found
        ['name' => 'E', 'stats' => ['age' => 40], 'address' => ['city' => 'Ist', 'zip' => 6]],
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

    public static function filters(): array
    {
        return [
            'nested equality' => [['address.city' => 'Ist'], [0, 4]],
            'the literal key' => [['address.city' => 'Izm'], [2]],
            'exists' => [['address.city' => ['$exists' => true]], [0, 1, 2, 4]],
            'not there' => [['address.city' => ['$exists' => false]], [3]],
            'range' => [['stats.age' => ['$gt' => 28]], [0, 4]],
            'deeper range' => [['address.zip' => ['$lt' => 10]], [4]],
            'list element' => [['tags.0' => 'x'], [0]],
            'list element 2' => [['tags.0' => 'y'], [1]],
            'ne matches the missing' => [['address.city' => ['$ne' => 'Ist']], [1, 2, 3]],
            'or of paths' => [['$or' => [['address.city' => 'Ank'], ['stats.age' => 40]]], [1, 4]],
            'in' => [['address.city' => ['$in' => ['Ank', 'Izm']]], [1, 2]],
            'whole object' => [['address' => ['city' => 'Ank']], [1]],
        ];
    }

    private function load(array $config, bool $indexed): \noneDB
    {
        $db = $this->db($config);
        $db->insert('p', self::PEOPLE);
        if ($indexed) {
            foreach (['address.city', 'stats.age', 'address.zip', 'tags.0'] as $field) {
                $this->assertTrue($db->createFieldIndex('p', $field)['success'], $field);
            }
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
    public function filtersReadPaths(array $config, bool $indexed): void
    {
        $db = $this->load($config, $indexed);
        foreach (self::filters() as $label => [$filter, $keys]) {
            $this->assertSame($keys, self::keys($db->find('p', $filter)), "find $label");
            $this->assertSame(count($keys), $db->count('p', $filter), "count $label");
            $this->assertSame($keys, self::keys($db->query('p')->where($filter)->get()), "query $label");
        }
        if ($indexed) {
            $this->assertSame('index', $db->query('p')->where(['address.city' => 'Ist'])->explain()['access'], 'the index of a path is used');
            $this->assertSame([0, 4], $db->getKeysFromFieldIndex('p', 'address.city', 'Ist'));
            $fx = $this->dbPath('p', 'fx', 'address.city', $config['shardingEnabled'] ? 0 : null);
            [$header] = $this->readFieldIndexFile($fx);
            $this->assertSame(2, $header['v'], 'a dotted field name: v 2');
        }
        // The query builder's other filters
        $this->assertSame([1, 2], self::keys($db->query('p')->whereIn('address.city', ['Ank', 'Izm'])->get()));
        $this->assertSame([1, 2, 3], self::keys($db->query('p')->whereNotIn('address.city', ['Ist'])->get()));
        $this->assertSame([1], self::keys($db->query('p')->like('address.city', '^A')->get()));
        $this->assertSame([0, 2, 3, 4], self::keys($db->query('p')->notLike('address.city', '^A')->get()));
        $this->assertSame([0, 1], self::keys($db->query('p')->between('stats.age', 25, 30)->get()));
        $this->assertSame([2, 3, 4], self::keys($db->query('p')->notBetween('stats.age', 25, 30)->get()));
        $this->assertSame([1], self::keys($db->query('p')->search('ank', ['address.city'])->get()));
        $this->assertSame([1, 2, 3], self::keys($db->query('p')->whereNot(['address.city' => 'Ist'])->get()));
        // The facade's helpers
        $this->assertSame([0], self::keys($db->between('p', 'stats.age', 26, 35)));
        $this->assertSame([0, 2, 4], self::keys($db->like('p', 'address.city', '^I')));
    }

    /**
     * @test
     * @dataProvider setups
     */
    public function anIndexFollowsTheWritesAfterIt(array $config, bool $indexed): void
    {
        // The index exists first: every record reaches it through the lines written after it (replayed on lookups)
        $db = $this->db($config);
        $db->createFieldIndex('p', 'address.city');
        $db->insert('p', self::PEOPLE);
        $this->assertSame([0, 4], self::keys($db->find('p', ['address.city' => 'Ist'])));
        $db->update('p', [['key' => 4], ['set' => ['address.city' => 'Ank']]]);
        $db->update('p', [['key' => 3], ['set' => ['address' => ['city' => 'Ist']]]]);
        $this->assertSame([0, 3], self::keys($db->find('p', ['address.city' => 'Ist'])));
        $this->assertSame([1, 4], self::keys($db->find('p', ['address.city' => 'Ank'])));
        $this->assertSame([0, 3], $db->getKeysFromFieldIndex('p', 'address.city', 'Ist'));
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame([0, 3], self::keys($db->query('p')->where(['address.city' => 'Ist'])->get()), 'a new process: pages and the tail');
        $this->assertTrue($db->checkIntegrity('p')['ok']);
    }

    /**
     * @test
     * @dataProvider setups
     */
    public function aPointLookupReadsTheLinesAfterTheIndexAsPaths(array $config, bool $indexed): void
    {
        // A process's first operation looks a value up in the index's pages, then replays the lines written after it
        // (STORAGE_FORMAT §6.5.1 lookup step 4): those lines are read as paths too
        $db = $this->load($config, true);
        $db->insert('p', [['name' => 'F', 'address' => ['city' => 'Tail']], ['name' => 'G', 'address' => ['city' => 'Ist']]]);
        $db->update('p', [['key' => 0], ['set' => ['address.city' => 'Tail']]]);
        $out = $this->runChild('$db = ' . $this->childDb($config) . ';
            echo json_encode([array_column($db->find("p", ["address.city" => "Tail"]), "key"), array_column($db->find("p", ["address.city" => "Ist"]), "key")]);');
        $this->assertSame('[[0,5],[4,6]]', $out);
    }

    /**
     * @test
     * @dataProvider setups
     */
    public function resultsAndAggregatesReadPaths(array $config, bool $indexed): void
    {
        $db = $this->load($config, $indexed);
        // sort: missing (null) first, ties in key order
        $this->assertSame([2, 3, 1, 0, 4], self::keys($db->query('p')->sort('stats.age')->get()));
        $this->assertSame([4, 0, 1, 2, 3], self::keys($db->query('p')->sort('stats.age', 'desc')->get()));
        // select/except: nested projection; the literal key wins
        $selected = $db->query('p')->select(['name', 'address.city'])->get();
        $this->assertSame(['name' => 'A', 'address' => ['city' => 'Ist'], 'key' => 0], $selected[0]);
        $this->assertSame(['name' => 'C', 'address.city' => 'Izm', 'key' => 2], $selected[2]);
        $this->assertSame(['name' => 'D', 'key' => 3], $selected[3]);
        $this->assertSame(
            ['name' => 'A', 'address' => ['city' => 'Ist'], 'stats' => ['age' => 30], 'tags' => ['x', 'y'], 'key' => 0],
            $db->query('p')->except(['address.zip'])->first()
        );
        // distinct, aggregates
        $this->assertSame(['Ist', 'Ank', 'Izm'], $db->distinct('p', 'address.city'));
        $this->assertSame(['Ist', 'Ank', 'Izm'], $db->query('p')->distinct('address.city'));
        $this->assertSame(95, $db->sum('p', 'stats.age'));
        $this->assertSame(95, $db->query('p')->sum('stats.age'));
        $this->assertSame(95 / 3, $db->avg('p', 'stats.age'));
        $this->assertSame(25, $db->min('p', 'stats.age'));
        $this->assertSame(40, $db->query('p')->max('stats.age'));
        $this->assertSame(70, $db->sum('p', 'stats.age', ['address.city' => 'Ist']));
        // groupBy and having
        $this->assertSame(['Ist', 'Ank', 'Izm', null], array_column($db->query('p')->groupBy('address.city')->get(), '_group'));
        $this->assertSame(['Ist'], array_column($db->query('p')->groupBy('address.city')->having('sum:stats.age', '>', 50)->get(), '_group'));
        // join on paths
        $db->insert('orders', [['item' => 'pen', 'buyer' => ['name' => 'B']], ['item' => 'ink', 'buyer' => ['name' => 'Z']]]);
        $joined = $db->query('orders')->join('p', 'buyer.name', 'name', 'person')->get();
        $this->assertSame('Ank', $joined[0]['person']['address']['city']);
        $this->assertNull($joined[1]['person']);
        // writes by paths
        $this->assertSame(['n' => 1, 'fields_removed' => ['address.zip']], $db->query('p')->where(['key' => 0])->removeFields(['address.zip']));
        $this->assertSame(['city' => 'Ist'], $db->find('p', ['key' => 0])[0]['address']);
        $this->assertSame(['n' => 2], $db->update('p', [['address.city' => 'Ist'], ['set' => ['address.seen' => true]]]));
        $this->assertSame([0, 4], self::keys($db->find('p', ['address.seen' => true])));
        $this->assertSame(['n' => 1], $db->update('p', [['key' => 2], ['set' => ['address.city' => 'Bur']]]), 'the literal key is set');
        $this->assertSame(['name' => 'C', 'address.city' => 'Bur', 'address' => ['city' => 'Ist'], 'key' => 2], $db->find('p', ['key' => 2])[0]);
    }

    /**
     * @test
     * @dataProvider setups
     */
    public function rulesWorkOnPaths(array $config, bool $indexed): void
    {
        $db = $this->db($config);
        $db->insert('u', [['contact' => ['email' => 'a@x']], ['contact' => ['email' => 'b@x']], ['contact' => []]]);
        $this->assertSame(['ok' => true], $db->setRules('u', ['unique' => ['contact.email'], 'ttl' => ['field' => 'meta.exp', 'seconds' => 0]]));
        $this->assertSame(['n' => 0, 'error' => 'unique: \'contact.email\' already holds "a@x"'], $db->insert('u', ['contact' => ['email' => 'a@x']]));
        $this->assertSame(['n' => 0, 'error' => 'unique: \'contact.email\' already holds "b@x"'], $db->update('u', [['key' => 2], ['set' => ['contact.email' => 'b@x']]]));
        $this->assertSame(['n' => 1], $db->update('u', [['key' => 2], ['set' => ['contact.email' => 'c@x']]]));
        // An expiry in a nested field: the purge after this write removes it
        $db->insert('u', [['contact' => ['email' => 'd@x'], 'meta' => ['exp' => time() - 5]]]);
        $this->assertSame(['a@x', 'b@x', 'c@x'], array_map(function ($r) {
            return $r['contact']['email'];
        }, $db->find('u', 0)));
        $this->assertSame(
            ['ok' => false, 'error' => "unique: 'contact.email' holds a value more than once, or a value that isn't a scalar", 'violations' => 1, 'keys' => [4]],
            (function () use ($db) {
                // An engine without rules wrote a duplicate (key 4: key 3 was the purged record, never used again)
                $db->setRules('u', []);
                $db->insert('u', ['contact' => ['email' => 'a@x']]);
                return $db->setRules('u', ['unique' => ['contact.email']]);
            })()
        );
    }

    /**
     * @test
     * @dataProvider setups
     */
    public function anIndexOfADottedNameOfVersionOneIsBuiltAgain(array $config, bool $indexed): void
    {
        // The index file of "address.city" as 4.0 wrote it: values of the top-level key of that name only (record 2)
        $db = $this->load($config, true);
        $segment = $config['shardingEnabled'] ? 1 : null; // record 2: shard 1 (keys 2-3) when sharded
        $fx = $this->dbPath('p', 'fx', 'address.city', $segment);
        [$header] = $this->readFieldIndexFile($fx);
        // Exactly as 4.0 wrote it (one key a bucket: the key itself; one entry, one key): only its v tells it apart
        $old = ['kind' => 'fx', 'v' => 1, 'field' => 'address.city'] + array_diff_key($header, array_flip(['kind', 'v', 'field', 'w', 'pg']));
        $old['c'] = 1;
        $old['n'] = 1;
        $this->writeFieldIndexFile($fx, $old, ['sIzm' => 2]);
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        // checkIntegrity() doesn't compare a file of another version (built on first use): nothing to report
        $report = $db->checkIntegrity('p');
        $this->assertSame([true, []], [$report['ok'], $report['indexMismatches']], 'the v 1 file is not compared');
        $this->assertSame([0, 4], self::keys($db->find('p', ['address.city' => 'Ist'])), 'not answered by the v 1 file');
        $this->assertSame([2], self::keys($db->find('p', ['address.city' => 'Izm'])));
        [$header] = $this->readFieldIndexFile($fx);
        $this->assertSame(2, $header['v'], 'built again as v 2');
        $this->assertTrue($db->checkIntegrity('p')['ok']);
    }

    /**
     * @test
     */
    public function aGlobalIndexOfADottedNameOfVersionOneIsNotTrusted(): void
    {
        // A .gfx of "address.city" as 4.0 wrote it, fitting every shard, whose filters say no shard holds any value of
        // it: trusted, it would skip every shard
        $config = ['shardingEnabled' => true, 'shardSize' => 2];
        $db = $this->load($config, true);
        $this->assertSame([0, 4], self::keys($db->find('p', ['address.city' => 'Ist'])));
        $gfx = $this->dbPath('p', 'gfx', 'address.city');
        [$header] = $this->readGlobalFieldFile($gfx);
        $this->assertSame(2, $header['v']);
        $old = ['v' => 1, 'field' => 'address.city', 'le' => $header['le'], 'bits' => $header['bits'], 'width' => $header['width'], 'sh' => (array)$header['sh']];
        $empty = array_fill_keys(array_keys((array)$header['sh']), str_repeat("\0", intdiv($header['bits'], 8)));
        $this->writeGlobalFieldFile($gfx, $old, $empty);
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame([0, 4], self::keys($db->find('p', ['address.city' => 'Ist'])), 'no shard skipped by the v 1 file');
        $this->assertSame([0, 4], self::keys($db->query('p')->where(['address.city' => 'Ist'])->get()));
        [$header] = $this->readGlobalFieldFile($gfx);
        $this->assertSame(2, $header['v'], 'built again as v 2');
    }

    /**
     * @test docs/API.md "Helpers on arrays of records": sort() takes a field or a field path, read as filters read
     * it (a top-level field of the very name first, QUERY.md "Field Paths"), in the total order of sort() (a missing
     * value first)
     */
    public function theFacadeSortsRecordsByAPath(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $records = [
            ['name' => 'Ada', 'address' => ['city' => 'Izmir']],
            ['name' => 'Can', 'address' => ['city' => 'Ankara']],
            ['name' => 'Efe'],
            ['name' => 'Gul', 'address.city' => 'Bursa'],
        ];
        $this->assertSame(['Efe', 'Can', 'Gul', 'Ada'], array_column($db->sort($records, 'address.city'), 'name'));
        $this->assertSame(['Ada', 'Gul', 'Can', 'Efe'], array_column($db->sort($records, 'address.city', 'desc'), 'name'));
    }
}
