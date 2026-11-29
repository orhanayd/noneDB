<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * Upsert and findOneAndUpdate / findOneAndDelete (v4.1 SPEC §4, §5): the record an upsert builds, the options,
 * the first record of a sorted query taken atomically. Expected records are built from the SPEC by hand.
 */
class UpsertTest extends RegressionTestCase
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
    public function anUpsertInsertsTheFiltersEqualitiesThenItsOperators(array $config): void
    {
        $db = $this->db($config);
        $db->insert('u', [['email' => 'z@x'], ['email' => 'y@x']]);
        $filter = ['email' => 'a@x', 'age' => ['$gt' => 1], 'role' => ['$eq' => 'admin'], '$and' => [['team' => 't1']],
            '$or' => [['x' => 1]], 'o.p' => 5];
        $ops = ['set' => ['name' => 'A'], 'setOnInsert' => ['created' => 1], 'inc' => ['logins' => 1]];
        $this->assertSame(['n' => 0, 'upserted' => 2], $db->update('u', [$filter, $ops], ['upsert' => true]));
        $this->assertSame(['email' => 'a@x', 'role' => 'admin', 'team' => 't1', 'o' => ['p' => 5], 'created' => 1, 'name' => 'A',
            'logins' => 1, 'key' => 2], $db->find('u', ['key' => 2])[0]);
        // Now it matches: an update, setOnInsert left out
        $this->assertSame(
            ['n' => 0, 'upserted' => 3],
            $db->update('u', [['email' => 'a@x', 'logins' => 5], $ops], ['upsert' => true]),
            'a filter that matches nothing upserts again'
        );
        $this->assertSame(['n' => 1], $db->update('u', [['email' => 'a@x', 'team' => 't1'], ['inc' => ['logins' => 1], 'setOnInsert' => ['created' => 2]]], ['upsert' => true]));
        $this->assertSame(2, $db->find('u', ['key' => 2])[0]['logins']);
        $this->assertSame(1, $db->find('u', ['key' => 2])[0]['created']);
        // The filter's logins 5, then setOnInsert, then set and inc (5 + 1)
        $this->assertSame(['email' => 'a@x', 'logins' => 6, 'created' => 1, 'name' => 'A', 'key' => 3], $db->find('u', ['key' => 3])[0]);
        // Without upsert nothing is inserted
        $this->assertSame(['n' => 0], $db->update('u', [['email' => 'new@x'], ['set' => ['a' => 1]]]));
        $this->assertSame(['n' => 0], $db->update('u', [['email' => 'new@x'], ['set' => ['a' => 1]]], ['upsert' => false]));
        $this->assertSame(4, $db->count('u'));
        $this->assertSame('update', $db->getDurability()['lastOperation']['op']);
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function theQueryBuilderUpsertsFromItsWhereGroups(array $config): void
    {
        $db = $this->db($config);
        $q = function () use ($db) {
            return $db->query('qb')->where(['email' => 'b@x'])->where(['team' => ['$eq' => 't2'], 'age' => ['$gte' => 18]])->orWhere(['vip' => true]);
        };
        $this->assertSame(['n' => 0, 'upserted' => 0], $q()->upsert(['set' => ['n' => 1], 'setOnInsert' => ['since' => 2026]]));
        $this->assertSame([['email' => 'b@x', 'team' => 't2', 'since' => 2026, 'n' => 1, 'key' => 0]], $db->find('qb', 0));
        // The new record has no age: the second where() group doesn't match it, nor does orWhere(): another one
        $this->assertSame(['n' => 0, 'upserted' => 1], $q()->upsert(['inc' => ['n' => 1]]));
        $this->assertSame(['n' => 2], $db->query('qb')->where(['email' => 'b@x'])->upsert(['inc' => ['n' => 1], 'setOnInsert' => ['since' => 1]]));
        $this->assertSame([['email' => 'b@x', 'team' => 't2', 'since' => 2026, 'n' => 2, 'key' => 0],
            ['email' => 'b@x', 'team' => 't2', 'n' => 2, 'key' => 1]], $db->find('qb', 0));
    }

    /**
     * @test
     */
    public function invalidUpsertsChangeNothing(): void
    {
        $db = $this->db();
        $this->assertSame(['n' => 0, 'error' => 'upsert filter cannot contain key'], $db->update('e', [['key' => 5], ['set' => ['a' => 1]]], ['upsert' => true]));
        $this->assertSame(['n' => 0, 'error' => 'upsert filter cannot contain key'], $db->update('e', [['$and' => [['key' => 5]]], ['set' => ['a' => 1]]], ['upsert' => true]));
        $this->assertSame(['n' => 0, 'error' => 'upsert filter cannot contain key'], $db->query('e')->where(['key' => 5])->upsert(['set' => ['a' => 1]]));
        $this->assertSame(['n' => 0, 'error' => 'upsert would insert an empty record'], $db->update('e', [[], ['unset' => ['a']]], ['upsert' => true]));
        $this->assertSame(['n' => 0, 'error' => 'upsert would insert an empty record'], $db->update('e', [['$or' => [['a' => 1]]], ['inc' => []]], ['upsert' => true]));
        foreach ([['upsert' => 1], ['upsert' => 'true'], ['upsrt' => true], 'x'] as $options) {
            try {
                $db->update('e', [['a' => 1], ['set' => ['b' => 1]]], $options);
                $this->fail('options ' . json_encode($options));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('noneDB: ', $e->getMessage());
            }
        }
        $this->assertSame([], $db->getDBs(), 'no database was created');
        // A missing database: created as an insert would; without autoCreateDB the upsert is refused
        $this->assertSame(['n' => 0, 'upserted' => 0], $db->update('made', [['a' => 1], ['set' => ['b' => 2]]], ['upsert' => true]));
        $this->assertSame([['a' => 1, 'b' => 2, 'key' => 0]], $db->find('made', 0));
        $strict = $this->db(['autoCreateDB' => false]);
        $this->assertSame(['n' => 0, 'error' => 'Database does not exist'], $strict->update('none', [['a' => 1], ['set' => ['b' => 2]]], ['upsert' => true]));
        $this->assertFalse($strict->checkDB('none'));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function findOneAndUpdateTakesTheFirstRecordOfTheQuery(array $config): void
    {
        $db = $this->db($config);
        $db->insert('jobs', [
            ['job' => 'a', 'status' => 'pending', 'priority' => 1],
            ['job' => 'b', 'status' => 'pending', 'priority' => 3],
            ['job' => 'c', 'status' => 'done', 'priority' => 9],
            ['job' => 'd', 'status' => 'pending', 'priority' => 2],
        ]);
        $pending = function () use ($db) {
            return $db->query('jobs')->where(['status' => 'pending'])->sort('priority', 'desc');
        };
        $this->assertSame(
            ['job' => 'b', 'status' => 'pending', 'priority' => 3, 'key' => 1],
            $pending()->findOneAndUpdate(['set' => ['status' => 'taken']]),
            'before (the default)'
        );
        $this->assertSame(
            ['job' => 'd', 'status' => 'taken', 'priority' => 2, 'by' => 7, 'key' => 3],
            $pending()->findOneAndUpdate(['set' => ['status' => 'taken', 'by' => 7]], ['return' => 'after'])
        );
        $this->assertSame($db->find('jobs', ['key' => 3])[0], ['job' => 'd', 'status' => 'taken', 'priority' => 2, 'by' => 7, 'key' => 3]);
        $this->assertSame('findOneAndUpdate', $db->getDurability()['lastOperation']['op']);
        $this->assertNull($pending()->limit(0)->findOneAndUpdate(['set' => ['status' => 'taken']]));
        // The query keeps its limit for what follows: findOneAndUpdate() takes one record, get() still sees all
        $reused = $db->query('jobs')->sort('priority');
        $this->assertSame('a', $reused->findOneAndUpdate(['set' => ['seen' => 1]], ['return' => 'after'])['job']);
        $this->assertSame(['a', 'd', 'b', 'c'], array_column($reused->get(), 'job'));
        $this->assertSame(['n' => 1], $db->update('jobs', [['job' => 'a'], ['unset' => ['seen']]]));
        $this->assertSame('a', $pending()->offset(0)->findOneAndUpdate(['inc' => ['tries' => 1]], ['return' => 'after'])['job']);
        $this->assertSame(
            ['job' => 'a', 'status' => 'pending', 'priority' => 1, 'tries' => 1, 'key' => 0],
            $pending()->findOneAndDelete()
        );
        $this->assertSame('findOneAndDelete', $db->getDurability()['lastOperation']['op']);
        $this->assertNull($pending()->findOneAndDelete());
        $this->assertNull($pending()->findOneAndUpdate(['set' => ['x' => 1]]));
        $this->assertSame(['b', 'c', 'd'], array_column($db->find('jobs', 0), 'job'));
        // offset() picks the next one
        $this->assertSame('b', $db->query('jobs')->sort('priority')->offset(1)->findOneAndUpdate(['set' => ['seen' => true]])['job'], 'd 2, b 3, c 9');
        // upsert: nothing matched
        $this->assertSame(
            ['job' => 'e', 'status' => 'new', 'tries' => 1, 'key' => 4],
            $db->query('jobs')->where(['job' => 'e'])->findOneAndUpdate(['set' => ['status' => 'new'], 'inc' => ['tries' => 1]], ['return' => 'after', 'upsert' => true])
        );
        $this->assertNull($db->query('jobs')->where(['job' => 'f'])->findOneAndUpdate(['set' => ['status' => 'new']], ['upsert' => true]));
        $this->assertSame(['job' => 'f', 'status' => 'new', 'key' => 5], $db->find('jobs', ['job' => 'f'])[0]);
    }

    /**
     * @test
     */
    public function findOneAndUpdateRefusesInvalidCalls(): void
    {
        $db = $this->db();
        $db->insert('j', [['a' => 1]]);
        $calls = [
            function () use ($db) {
                $db->query('j')->findOneAndUpdate(['set' => ['a' => 2]], ['return' => 'new']);
            },
            function () use ($db) {
                $db->query('j')->findOneAndUpdate(['set' => ['a' => 2]], ['retrun' => 'after']);
            },
            function () use ($db) {
                $db->query('j')->findOneAndUpdate(['set' => ['a' => 2]], ['upsert' => 'yes']);
            },
            function () use ($db) {
                $db->query('j')->findOneAndUpdate(['bad' => ['a' => 2]]);
            },
            function () use ($db) {
                $db->query('j')->where(['key' => 0])->findOneAndUpdate(['set' => ['a' => 2]], ['upsert' => true]);
            },
        ];
        foreach ($calls as $i => $call) {
            try {
                $call();
                $this->fail("call $i");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('noneDB: ', $e->getMessage(), "call $i");
            }
        }
        foreach ([
            function () use ($db) {
                $db->query('j')->groupBy('a')->findOneAndUpdate(['set' => ['a' => 2]]);
            },
            function () use ($db) {
                $db->query('j')->groupBy('a')->findOneAndDelete();
            },
        ] as $call) {
            try {
                $call();
                $this->fail('groupBy');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('groupBy()', $e->getMessage());
            }
        }
        $this->assertSame([['a' => 1, 'key' => 0]], $db->find('j', 0));
    }
}
