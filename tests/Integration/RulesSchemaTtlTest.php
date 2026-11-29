<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * Schemas and TTL rules (v4.1 SPEC §9.2, §9.3): each constraint and its message, every write checked, the data a
 * new schema applies to; records expiring by a field, purged on request and after writes.
 */
class RulesSchemaTtlTest extends RegressionTestCase
{
    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 3]],
        ];
    }

    private const SCHEMA = [
        'required' => ['name', 'address.city'],
        'fields' => [
            'name' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 5],
            'age' => ['type' => ['int', 'null'], 'min' => 0, 'max' => 150],
            'score' => ['type' => 'number', 'min' => 0.5],
            'role' => ['enum' => ['admin', 'user']],
            'tags' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 2],
            'email' => ['type' => 'string', 'pattern' => '^[^@\s]+@[^@\s]+$'],
            'meta' => ['type' => 'object'],
            'flag' => ['type' => 'bool'],
            'ratio' => ['type' => 'float'],
            'code' => ['pattern' => '^[a-z]+$'],
        ],
        'additional' => false,
    ];

    /** [record, the message of the first rule it breaks, or null] */
    public static function records(): array
    {
        $ok = ['name' => 'Ayşe', 'address' => ['city' => 'Ist']];
        return [
            'valid' => [$ok, null],
            'valid, every field' => [$ok + ['age' => null, 'score' => 1, 'role' => 'user', 'tags' => ['a'], 'email' => 'a@b.c', 'meta' => ['x' => 1],
                'flag' => false, 'ratio' => 0.5], null],
            'empty array is an object too' => [$ok + ['meta' => []], null],
            'name missing' => [['address' => ['city' => 'Ist']], "'name' is required"],
            'nested required missing' => [['name' => 'Ali', 'address' => ['town' => 'x']], "'address.city' is required"],
            'null is present' => [['name' => 'Ali', 'address' => ['city' => null]], null],
            'type' => [$ok + ['age' => 1.5], "'age' must be of type int|null"],
            'numeric string is no int' => [$ok + ['age' => '5'], "'age' must be of type int|null"],
            'bool is no number' => [$ok + ['score' => true], "'score' must be of type number"],
            'min' => [$ok + ['age' => -1], "'age' must be at least 0"],
            'max' => [$ok + ['age' => 151], "'age' must be at most 150"],
            'float min' => [$ok + ['score' => 0.25], "'score' must be at least 0.5"],
            'enum' => [$ok + ['role' => 'root'], "'role' must be one of the allowed values"],
            'enum is strict' => [$ok + ['role' => ['admin']], "'role' must be one of the allowed values"],
            'minLength counts characters' => [['name' => 'Ş', 'address' => ['city' => 'x']], "'name' must be at least 2 characters"],
            'maxLength counts characters' => [['name' => 'Şükrü', 'address' => ['city' => 'x']], null],
            'maxLength' => [['name' => 'Ahmetx', 'address' => ['city' => 'x']], "'name' must be at most 5 characters"],
            'minItems' => [$ok + ['tags' => []], "'tags' must have at least 1 items"],
            'maxItems' => [$ok + ['tags' => [1, 2, 3]], "'tags' must have at most 2 items"],
            'array type is a list' => [$ok + ['tags' => ['a' => 1]], "'tags' must be of type array"],
            'object type is a map' => [$ok + ['meta' => [1, 2]], "'meta' must be of type object"],
            'pattern' => [$ok + ['email' => 'no-at'], "'email' must match the pattern"],
            'pattern is case-sensitive and anchored by the pattern' => [$ok + ['email' => 'a@b c'], "'email' must match the pattern"],
            'pattern matches' => [$ok + ['code' => 'abc'], null],
            'pattern is case-sensitive' => [$ok + ['code' => 'ABC'], "'code' must match the pattern"],
            'additional field' => [$ok + ['x' => 1], "'x' is not allowed"],
            'float type' => [$ok + ['ratio' => 1], "'ratio' must be of type float"],
        ];
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function everyWriteIsCheckedAgainstTheSchema(array $config): void
    {
        $db = $this->db($config);
        $this->assertSame(['ok' => true], $db->setRules('s', ['schema' => self::SCHEMA]));
        $keys = 0;
        foreach (self::records() as $label => [$record, $error]) {
            $result = $db->insert('s', $record);
            if ($error === null) {
                $this->assertSame(['n' => 1, 'keys' => [$keys++]], $result, $label);
            } else {
                $this->assertSame(['n' => 0, 'error' => "schema: record #0: $error"], $result, $label);
            }
        }
        $count = $keys;
        $this->assertSame($count, $db->count('s'));
        // The position in an insert of several records
        $this->assertSame(
            ['n' => 0, 'error' => "schema: record #1: 'name' is required"],
            $db->insert('s', [['name' => 'Ali', 'address' => ['city' => 'x']], ['address' => ['city' => 'x']]])
        );
        // Updates: the record after the operators
        $this->assertSame(['n' => 0, 'error' => "schema: record 0: 'age' must be at most 150"], $db->update('s', [['key' => 0], ['set' => ['age' => 200]]]));
        $this->assertSame(['n' => 0, 'error' => "schema: record 0: 'name' is required"], $db->update('s', [['key' => 0], ['unset' => ['name']]]));
        // Required fields are checked first, then the fields in schema order, then fields not allowed
        $this->assertSame(['n' => 0, 'error' => "schema: record 0: 'name' is required"], $db->query('s')->where(['key' => 0])->modify(['rename' => ['name' => 'nick']]));
        $this->assertSame(['n' => 0, 'error' => "schema: record 0: 'nick' is not allowed"], $db->query('s')->where(['key' => 0])->modify(['set' => ['nick' => 'x']]));
        $this->assertSame(['n' => 1], $db->update('s', [['key' => 0], ['set' => ['age' => 30], 'inc' => ['score' => 1]]]));
        $this->assertSame(['n' => 0, 'error' => "schema: record 0: 'age' must be at most 150"], $db->increment('s', ['key' => 0], 'age', 200));
        $this->assertSame(
            ['results' => [], 'error' => "schema: record #0: 'name' is required", 'op' => 1],
            $db->bulkWrite('s', [['update', ['key' => 0], ['set' => ['age' => 31]]], ['insert', ['x' => 1]]])
        );
        $this->assertSame(30, $db->find('s', ['key' => 0])[0]['age'], 'the bulk was undone');
        $this->assertSame($count, $db->count('s'));
        // A buffered insert is checked before it is buffered
        $buffered = $this->db($config + ['bufferEnabled' => true]);
        $this->assertSame(['n' => 0, 'error' => "schema: record #0: 'name' is required"], $buffered->insert('s', ['address' => ['city' => 'x']]));
        $this->assertSame(['n' => 1], $buffered->insert('s', ['name' => 'Bob', 'address' => ['city' => 'x']]));
        $this->assertSame($count + 1, $db->count('s'));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aSchemaTheDataBreaksIsRefused(array $config): void
    {
        $db = $this->db($config);
        $db->insert('s', [['name' => 'ok'], ['name' => 5], ['name' => 'ok'], ['x' => 1], ['name' => 'fine'], ['name' => []]]);
        $schema = ['required' => ['name'], 'fields' => ['name' => ['type' => 'string']]];
        $this->assertSame(
            ['ok' => false, 'error' => "schema: record 1: 'name' must be of type string", 'violations' => 3, 'keys' => [1, 3, 5]],
            $db->setRules('s', ['schema' => $schema])
        );
        $this->assertSame(['unique' => [], 'ttl' => null, 'schema' => null], $db->getRules('s'));
        $db->delete('s', ['key' => [1, 3, 5]]);
        $this->assertSame(['ok' => true], $db->setRules('s', ['schema' => $schema]));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function expiredRecordsArePurged(array $config): void
    {
        $now = time();
        $db = $this->db($config);
        $db->insert('t', [
            ['n' => 0, 'at' => $now - 100],      // 0 expired (60 s after it)
            ['n' => 1, 'at' => $now + 1000],     // 1 not yet
            ['n' => 2, 'at' => (float)($now - 61)], // 2 expired
            ['n' => 3, 'at' => (string)($now - 100)], // 3 a numeric string: never
            ['n' => 4],                          // 4 no field: never
            ['n' => 5, 'at' => $now - 60],       // 5 at + 60 = now: expired
            ['n' => 6, 'at' => null],            // 6 never
        ]);
        $this->assertSame(['ok' => true], $db->setRules('t', ['ttl' => ['field' => 'at', 'seconds' => 60]]));
        // Reads don't hide them
        $this->assertSame(7, $db->count('t'));
        $this->assertSame(['n' => 3], $db->purgeExpired('t'));
        $this->assertSame([1, 3, 4, 6], array_column($db->find('t', 0), 'n'));
        $this->assertSame('purgeExpired', $db->getDurability()['lastOperation']['op']);
        $this->assertSame(['n' => 0], $db->purgeExpired('t'));
        $this->assertSame(['n' => 0], $db->purgeExpired('ghost'));
        $this->assertSame(['n' => 0], $db->purgeExpired('nottl'));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aWriteAfterAnExpiryPurgesWhatIsDue(array $config): void
    {
        $db = $this->db($config);
        $this->assertSame(['ok' => true], $db->setRules('t', ['ttl' => ['field' => 'at', 'seconds' => 0]]));
        $now = time();
        $ttlNext = function () use ($db) {
            return json_decode(trim(file_get_contents($this->dbPath('t', 'gen') . 'ttl.next')), true)['due'];
        };
        // Sharded (3 keys a shard): the earliest expiry left (key 3) is in the second shard, a later one in the first
        $db->insert('t', [['n' => 0, 'at' => $now - 10], ['n' => 1, 'at' => $now + 7200], ['n' => 2, 'at' => $now - 5], ['n' => 3, 'at' => $now + 3600]]);
        // That insert lowered the due time (records already expired): the purge after its commit removed them
        $this->assertSame([1, 3], array_column($db->find('t', 0), 'n'));
        $this->assertSame('insert', $db->getDurability()['lastOperation']['op'], 'the purge is no operation of its own');
        $this->assertSame($now + 3600, $ttlNext(), 'the earliest expiry left');
        // Nothing due: a write purges nothing
        $db->insert('t', ['n' => 4, 'at' => $now + 9000]);
        $this->assertSame([1, 3, 4], array_column($db->find('t', 0), 'n'));
        $this->assertSame($now + 3600, $ttlNext());
        // A record that expired already, while ttl.next says an hour: the insert lowers it, its purge removes the record
        $db->insert('t', ['n' => 5, 'at' => $now - 1]);
        $this->assertSame([1, 3, 4], array_column($db->find('t', 0), 'n'));
        $this->assertSame($now + 3600, $ttlNext());
        // A damaged or missing ttl.next means "due now": the next write looks, finds nothing expired, sets it again
        file_put_contents($this->dbPath('t', 'gen') . 'ttl.next', "garbage\n");
        $db->insert('t', ['n' => 6]);
        $this->assertSame([1, 3, 4, 6], array_column($db->find('t', 0), 'n'));
        $this->assertSame($now + 3600, $ttlNext());
        unlink($this->dbPath('t', 'gen') . 'ttl.next');
        $db->insert('t', ['n' => 7]);
        $this->assertSame($now + 3600, $ttlNext());
    }

    /**
     * @test docs/API.md "ttl": the field holds a Unix time, an int or a float; "other values never expire". A record
     * with such a value sets no due time, whatever the value would be as a number (docs/STORAGE_FORMAT.md §5.1
     * `ttl.next`: "the earliest time at which a record may have expired, or null when no record can expire";
     * "lowered before data that expires earlier is appended")
     * @dataProvider layouts
     */
    public function aValueThatNeverExpiresSetsNoDueTime(array $config): void
    {
        $db = $this->db($config);
        $this->assertSame(['ok' => true], $db->setRules('t', ['ttl' => ['field' => 'at', 'seconds' => 0]]));
        $now = time();
        $ttlNext = function () {
            return json_decode(trim(file_get_contents($this->dbPath('t', 'gen') . 'ttl.next')), true)['due'];
        };
        // The first write after the rule makes ttl.next: a numeric string, a bool, a list, null, no field
        $db->insert('t', [['n' => 0, 'at' => (string)($now + 60)], ['n' => 1, 'at' => true], ['n' => 2, 'at' => [$now + 30]], ['n' => 3, 'at' => null], ['n' => 4]]);
        $this->assertNull($ttlNext(), 'no record can expire');
        $db->insert('t', ['n' => 5, 'at' => (string)($now + 60)]);
        $this->assertNull($ttlNext(), 'a numeric string is no time');
        $db->insert('t', ['n' => 6, 'at' => $now + 3600]);
        $this->assertSame($now + 3600, $ttlNext(), 'the one record that can expire');
        $db->insert('t', ['n' => 7, 'at' => (string)($now + 60)]);
        $this->assertSame(['n' => 1], $db->update('t', [['n' => 5], ['set' => ['at' => (string)($now + 90)]]]));
        $this->assertSame($now + 3600, $ttlNext(), 'no write of a value that never expires moved it');
        $this->assertSame(['n' => 0], $db->purgeExpired('t'));
        $this->assertSame(range(0, 7), array_column($db->find('t', 0), 'n'));
    }

    /**
     * @test A purge reads a record before it deletes it: the TTL field's index says which records to look at, the
     * record says whether it has expired. An index that lists a record under an expired time while the record holds
     * a value that never expires (a numeric string here) costs that record nothing.
     * @dataProvider layouts
     */
    public function aPurgeDeletesNoRecordOnTheWordOfItsIndexAlone(array $config): void
    {
        $this->withoutCacheCheck('puts a field index in place that lists a record under a value the record does not hold');
        $db = $this->db($config);
        $now = time();
        // An hour and a half ago, with a rule of an hour: record 0 has expired; record 1 holds no time; record 2 has
        // no such field; record 3 expires later (sharded, 3 keys a shard: it is in the second shard)
        $db->insert('t', [['n' => 0, 'at' => $now - 5400], ['n' => 1, 'at' => (string)($now - 5400)], ['n' => 2], ['n' => 3, 'at' => $now + 10000]]);
        $this->assertSame($config['shardingEnabled'], $db->getShardInfo('t')['sharded']);
        $this->assertSame(['ok' => true], $db->setRules('t', ['ttl' => ['field' => 'at', 'seconds' => 3600]]));
        $this->assertSame([0], array_column($db->find('t', ['at' => $now - 5400]), 'n'), 'reads purge nothing; the index file exists');
        \noneDB::clearStaticCache();
        // The file as the engine made it, then with records 0 and 1 under the time of record 0
        $path = $this->dbPath('t', 'fx', 'at', $config['shardingEnabled'] ? 0 : null);
        [$header, $map] = \noneDB\Tests\Support\Formats::readFieldIndexFile($path);
        $time = \noneDB\Tests\Support\Formats::bucketIdOf($now - 5400);
        $later = $config['shardingEnabled'] ? [] : [\noneDB\Tests\Support\Formats::bucketIdOf($now + 10000) => 3];
        $own = [$time => 0, \noneDB\Tests\Support\Formats::bucketIdOf((string)($now - 5400)) => 1] + $later;
        ksort($own, SORT_STRING);
        ksort($map, SORT_STRING);
        $this->assertSame($own, $map);
        \noneDB\Tests\Support\Formats::writeFieldIndexFile($path, $header, [$time => [0, 1]] + $later);

        $db = $this->db($config);
        $this->assertSame(['n' => 1], $db->purgeExpired('t'), 'record 0, by what it holds');
        $this->assertSame([1, 2, 3], array_column($db->find('t', 0), 'n'), 'the numeric string stays');
        $this->assertSame((string)($now - 5400), $db->find('t', ['key' => 1])[0]['at']);
    }
}
