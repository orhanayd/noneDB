<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * Rules of a database (v4.1 SPEC §9, STORAGE_FORMAT §5.1 "rules"): setRules()/getRules(), unique values and
 * schemas enforced by every write, checked against the data a new rule applies to. Expected results come from
 * the SPEC's messages and from the records the tests write.
 */
class RulesTest extends RegressionTestCase
{
    private const NONE = ['unique' => [], 'ttl' => null, 'schema' => null];

    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 3]],
            'sharded, field indexes off' => [['shardingEnabled' => true, 'shardSize' => 3, 'fieldIndexEnabled' => false]],
        ];
    }

    private function rulesFile(string $db): string
    {
        return $this->dbPath($db, 'gen') . 'rules';
    }

    /**
     * @test
     */
    public function rulesAreSetReadAndRemoved(): void
    {
        $db = $this->db();
        $this->assertSame(self::NONE, $db->getRules('ghost'));
        $this->assertSame([], $db->getDBs(), 'reading rules creates nothing');
        $schema = ['required' => ['email'], 'fields' => ['age' => ['type' => ['int', 'null'], 'min' => 0]], 'additional' => true];
        $this->assertSame(['ok' => true], $db->setRules('r', ['unique' => ['email'], 'ttl' => ['field' => 'exp', 'seconds' => 60], 'schema' => $schema]));
        $this->assertSame(['unique' => ['email'], 'ttl' => ['field' => 'exp', 'seconds' => 60], 'schema' => $schema], $db->getRules('r'));
        $this->assertTrue($db->hasFieldIndex('r', 'email'), 'a unique field is indexed');
        $this->assertTrue($db->hasFieldIndex('r', 'exp'), 'a TTL field is indexed');
        // The file: one sealed record, members in the documented order
        $raw = file_get_contents($this->rulesFile('r'));
        $record = $this->openSealedRecord($raw, 'rules');
        $this->assertIsArray($record, $raw);
        $this->assertSame(['magic', 'kind', 'v', 'unique', 'ttl', 'schema', 'checksum'], array_keys($record));
        $this->assertSame([1, ['email'], ['field' => 'exp', 'seconds' => 60]], [$record['v'], $record['unique'], $record['ttl']]);
        $this->assertSame('setRules', $db->getDurability()['lastOperation']['op']);
        // A rule's field index can't be dropped; it can be rebuilt
        $this->assertSame(['success' => false, 'error' => "'email' is used by a rule"], $db->dropFieldIndex('r', 'email'));
        $this->assertTrue($db->rebuildFieldIndex('r', 'email')['success']);
        // Replaced as a whole
        $this->assertSame(['ok' => true], $db->setRules('r', ['unique' => ['name']]));
        $this->assertSame(['unique' => ['name'], 'ttl' => null, 'schema' => null], $db->getRules('r'));
        $this->assertTrue($db->dropFieldIndex('r', 'email')['success'], 'no rule uses it any more');
        // No rules: no file
        $this->assertSame(['ok' => true], $db->setRules('r', []));
        $this->assertSame(self::NONE, $db->getRules('r'));
        $this->assertFileDoesNotExist($this->rulesFile('r'));
        $this->assertSame(['ok' => true], $db->setRules('r', ['unique' => [], 'ttl' => null, 'schema' => null]));
        $this->assertFileDoesNotExist($this->rulesFile('r'));
        // A database that doesn't exist and can't be created
        $strict = $this->db(['autoCreateDB' => false]);
        $this->assertSame(['ok' => false, 'error' => 'Database does not exist'], $strict->setRules('none', ['unique' => ['a']]));
        $this->assertFalse($strict->checkDB('none'));
    }

    /**
     * @test
     */
    public function invalidRulesAreRefused(): void
    {
        $db = $this->db();
        $invalid = [
            'unknown key' => ['uniq' => ['a']],
            'unique not a list' => ['unique' => ['a' => true]],
            'unique of key' => ['unique' => ['key']],
            'unique twice' => ['unique' => ['a', 'a']],
            'unique empty name' => ['unique' => ['']],
            'unique of a number' => ['unique' => [5]],
            'ttl without seconds' => ['ttl' => ['field' => 'e']],
            'ttl negative' => ['ttl' => ['field' => 'e', 'seconds' => -1]],
            'ttl float seconds' => ['ttl' => ['field' => 'e', 'seconds' => 1.5]],
            'ttl of key' => ['ttl' => ['field' => 'key', 'seconds' => 1]],
            'ttl extra member' => ['ttl' => ['field' => 'e', 'seconds' => 1, 'x' => 1]],
            'schema not an array' => ['schema' => 'x'],
            'schema unknown member' => ['schema' => ['requred' => ['a']]],
            'required not a list' => ['schema' => ['required' => 'a']],
            'unknown constraint' => ['schema' => ['fields' => ['a' => ['maxLen' => 3]]]],
            'unknown type' => ['schema' => ['fields' => ['a' => ['type' => 'integer']]]],
            'empty type list' => ['schema' => ['fields' => ['a' => ['type' => []]]]],
            'min above max' => ['schema' => ['fields' => ['a' => ['min' => 5, 'max' => 1]]]],
            'min not a number' => ['schema' => ['fields' => ['a' => ['min' => '1']]]],
            'negative maxLength' => ['schema' => ['fields' => ['a' => ['maxLength' => -1]]]],
            'minItems above maxItems' => ['schema' => ['fields' => ['a' => ['minItems' => 3, 'maxItems' => 2]]]],
            'empty enum' => ['schema' => ['fields' => ['a' => ['enum' => []]]]],
            'broken pattern' => ['schema' => ['fields' => ['a' => ['pattern' => '(']]]],
            'additional not a bool' => ['schema' => ['additional' => 'no']],
            'not an array' => 'x',
        ];
        foreach ($invalid as $label => $rules) {
            try {
                $db->setRules('r', $rules);
                $this->fail("$label: accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('noneDB: ', $e->getMessage(), $label);
            }
        }
        $this->assertSame([], $db->getDBs(), 'nothing was created');
    }

    /**
     * @test the builder's removeFields() of a field the schema requires is refused as every write of the builder is
     * (docs/QUERY.md "Writes": a refused write changes nothing and answers ['n' => 0, 'error' => ...]); inside a
     * transaction it throws WRITE_REJECTED (docs/API.md "Transactions")
     * @dataProvider layouts
     */
    public function aRemoveFieldsTheSchemaRefusesAnswersItsError(array $config): void
    {
        $db = $this->db($config);
        $db->insert('rf', [['email' => 'a@x', 'n' => 1], ['email' => 'b@x', 'n' => 2], ['email' => 'c@x', 'n' => 3], ['email' => 'd@x', 'n' => 4]]);
        $this->assertSame(['ok' => true], $db->setRules('rf', ['schema' => ['required' => ['email']]]));
        $before = $db->find('rf', 0);
        $modify = $db->query('rf')->where(['n' => 2])->modify(['unset' => ['email']]);
        $this->assertSame(0, $modify['n']);
        $this->assertIsString($modify['error']);
        $answer = $db->query('rf')->where(['n' => 2])->removeFields(['email']);
        $this->assertSame(['n' => 0, 'fields_removed' => [], 'error' => $modify['error']], $answer, 'the answer of a refused write');
        $this->assertSame($before, $db->find('rf', 0), 'nothing changed');
        // A field the schema doesn't require goes as before
        $this->assertSame(['n' => 4, 'fields_removed' => ['n']], $db->query('rf')->removeFields(['n']));
        // The refusal of the same record outside a transaction gives the message (docs/API.md: "noneDB: " and the text
        // that error carries outside)
        $outside = $db->query('rf')->where(['email' => 'a@x'])->modify(['unset' => ['email']]);
        try {
            $db->transaction(['rf'], function (\noneDB $db) {
                $db->query('rf')->where(['email' => 'a@x'])->removeFields(['email']);
            });
            $this->fail('a refused removeFields() inside a transaction throws');
        } catch (\RuntimeException $e) {
            $this->assertSame(\noneDB::WRITE_REJECTED, $e->getCode());
            $this->assertSame('noneDB: ' . $outside['error'], $e->getMessage());
        }
        $this->assertSame(4, $db->count('rf', ['email' => ['$exists' => true]]), 'the transaction changed nothing');
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function uniqueValuesAreEnforcedByEveryWrite(array $config): void
    {
        $db = $this->db($config);
        $db->insert('u', [['email' => 'a@x', 'n' => 1], ['email' => 'b@x', 'n' => 1], ['n' => 2], ['email' => null], ['email' => 'c@x']]);
        $this->assertSame(['ok' => true], $db->setRules('u', ['unique' => ['email']]));
        $before = $db->find('u', 0);
        $dup = 'unique: \'email\' already holds "a@x"';
        // insert
        $this->assertSame(['n' => 0, 'error' => $dup], $db->insert('u', ['email' => 'a@x']));
        $this->assertSame(['n' => 0, 'error' => 'unique: \'email\' already holds "d@x"'], $db->insert('u', [['email' => 'd@x'], ['email' => 'd@x']]), 'twice in one insert');
        $this->assertSame(['n' => 0, 'error' => "unique: 'email' of record #1 must be a scalar"], $db->insert('u', [['email' => 'e@x'], ['email' => ['x']]]));
        // update, upsert, increment, findOneAndUpdate, bulkWrite
        $this->assertSame(['n' => 0, 'error' => $dup], $db->update('u', [['email' => 'b@x'], ['set' => ['email' => 'a@x']]]));
        $this->assertSame(['n' => 0, 'error' => 'unique: \'email\' already holds "z@x"'], $db->update('u', [['n' => 1], ['set' => ['email' => 'z@x']]]), 'two records given one value');
        $this->assertSame(['n' => 0, 'error' => $dup], $db->update('u', [['email' => 'q@x'], ['set' => ['email' => 'a@x']]], ['upsert' => true]));
        $this->assertSame(['n' => 0, 'error' => $dup], $db->query('u')->where(['n' => 2])->modify(['set' => ['email' => 'a@x']]));
        try {
            $db->query('u')->where(['email' => 'c@x'])->findOneAndUpdate(['rename' => ['n' => 'x'], 'set' => ['email' => 'b@x']]);
            $this->fail('findOneAndUpdate');
        } catch (\RuntimeException $e) {
            $this->assertSame([\noneDB::WRITE_REJECTED, 'noneDB: unique: \'email\' already holds "b@x"'], [$e->getCode(), $e->getMessage()]);
        }
        $this->assertSame(['results' => [], 'error' => $dup, 'op' => 1], $db->bulkWrite('u', [['insert', ['email' => 'f@x']], ['insert', ['email' => 'a@x']]]));
        $this->assertSame($before, $db->find('u', 0), 'nothing changed');
        // Allowed: new values, null and missing as often as wanted, a record keeping its own value, types apart.
        // Refused writes appended nothing, except the bulkWrite's first insert, undone: its key goes to the next insert
        // in the single layout and stays unused in the sharded one, where keys are reserved first (DURABILITY.md §5)
        $k = $config['shardingEnabled'] ? 6 : 5;
        $this->assertSame(['n' => 3, 'keys' => [$k, $k + 1, $k + 2]], $db->insert('u', [['email' => 'd@x'], ['email' => null], ['n' => 3]]));
        $this->assertSame(['n' => 2, 'keys' => [$k + 3, $k + 4]], $db->insert('u', [['email' => null], ['email' => null]]), 'null twice in one insert');
        $k += 2;
        $this->assertSame(['n' => 1], $db->update('u', [['email' => 'a@x'], ['set' => ['email' => 'a@x', 'n' => 9]]]));
        $this->assertSame(['n' => 2, 'keys' => [$k + 3, $k + 4]], $db->insert('u', [['email' => 1], ['email' => '1']]), 'typed: 1 and "1" differ');
        $this->assertSame(['n' => 0, 'error' => "unique: 'email' already holds 1"], $db->insert('u', ['email' => 1]));
        $this->assertSame(['n' => 1], $db->update('u', [['email' => 'b@x'], ['set' => ['email' => 'B@x']]]));
        $this->assertSame(['n' => 1, 'keys' => [$k + 5]], $db->insert('u', ['email' => 'b@x']), 'a value a record gave up is free');
        $this->assertSame(['n' => 1], $db->delete('u', ['email' => 'c@x']));
        $this->assertSame(['n' => 1, 'keys' => [$k + 6]], $db->insert('u', ['email' => 'c@x']), 'a deleted record frees its value');
        $emails = array_values(array_filter(array_column($db->find('u', 0), 'email'), function ($e) {
            return $e !== null;
        }));
        $this->assertSame(count($emails), count(array_unique(array_map('serialize', $emails))));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aUniqueRuleOverDuplicatesIsRefused(array $config): void
    {
        $db = $this->db($config);
        $db->insert('d', [['e' => 'x'], ['e' => 'y'], ['e' => 'x'], ['e' => [1]], ['e' => 'z'], ['e' => 'x'], ['e' => 'y']]);
        $this->assertSame(
            ['ok' => false, 'error' => "unique: 'e' holds a value more than once, or a value that isn't a scalar", 'violations' => 4, 'keys' => [2, 3, 5, 6]],
            $db->setRules('d', ['unique' => ['e']])
        );
        $this->assertSame(self::NONE, $db->getRules('d'));
        $this->assertFalse($db->hasFieldIndex('d', 'e'), 'the index it made for the rule is gone');
        $this->assertFileDoesNotExist($this->rulesFile('d'));
        // An index that was there stays
        $db->createFieldIndex('d', 'e');
        $db->setRules('d', ['unique' => ['e']]);
        $this->assertTrue($db->hasFieldIndex('d', 'e'));
        $db->delete('d', ['key' => [2, 3, 5, 6]]);
        $this->assertSame(['ok' => true], $db->setRules('d', ['unique' => ['e']]));
    }

    /**
     * @test
     */
    public function aUniqueRuleBypassesTheWriteBuffer(): void
    {
        $db = $this->db(['bufferEnabled' => true]);
        $db->setRules('ub', ['unique' => ['e']]);
        $this->assertSame(['n' => 2, 'keys' => [0, 1]], $db->insert('ub', [['e' => 1], ['e' => 2]]), 'written directly: keys at once');
        $this->assertSame(['n' => 0, 'error' => "unique: 'e' already holds 1"], $db->insert('ub', ['e' => 1]));
        $this->assertSame(['exists' => false, 'size' => 0, 'records' => 0], $db->getBufferInfo('ub')['buffers']['main']);
        // Without a unique rule the buffer is used again
        $db->setRules('ub', []);
        $this->assertSame(['n' => 1], $db->insert('ub', ['e' => 1]));
    }

    /**
     * @test
     */
    public function anotherProcessSeesANewRuleAtOnce(): void
    {
        $db = $this->db();
        $db->insert('p', ['e' => 'x']);
        $this->assertSame(['n' => 1, 'keys' => [1]], $db->insert('p', ['e' => 'y']), 'no rule yet: cached as none');
        $out = $this->runChild('$db = ' . $this->childDb() . '; echo json_encode($db->setRules("p", ["unique" => ["e"]]));');
        $this->assertSame('{"ok":true}', $out);
        $this->assertSame(['n' => 0, 'error' => 'unique: \'e\' already holds "x"'], $db->insert('p', ['e' => 'x']), 'the rule of the other process applies');
        $this->runChild('$db = ' . $this->childDb() . '; $db->setRules("p", []);');
        $this->assertSame(['n' => 1, 'keys' => [2]], $db->insert('p', ['e' => 'x']), 'and so does its removal');
    }

    /**
     * @test ... and a rule another process replaces by another one. This process has read and applied the first
     * (it holds the rules it read while no process writes the database): its next write applies the second.
     */
    public function anotherProcessReplacesARuleAndThisOneAppliesTheNewOne(): void
    {
        $db = $this->db();
        $db->insert('p', [['e' => 'x', 'f' => 1], ['e' => 'y', 'f' => 2]]);
        $set = function (array $rules): string {
            return $this->runChild('$db = ' . $this->childDb() . '; echo json_encode($db->setRules("p", ' . var_export($rules, true) . '));');
        };
        $this->assertSame('{"ok":true}', $set(['unique' => ['e']]));
        $this->assertSame(['n' => 0, 'error' => 'unique: \'e\' already holds "x"'], $db->insert('p', ['e' => 'x', 'f' => 3]), 'the first rule, read and applied');
        $this->assertSame(['unique' => ['e'], 'ttl' => null, 'schema' => null], $db->getRules('p'));

        $this->assertSame('{"ok":true}', $set(['unique' => ['f']]));
        $this->assertSame(['n' => 1, 'keys' => [2]], $db->insert('p', ['e' => 'x', 'f' => 3]), 'e is unique no longer');
        $this->assertSame(['n' => 0, 'error' => "unique: 'f' already holds 1"], $db->insert('p', ['e' => 'z', 'f' => 1]), 'f is');
        $this->assertSame(['unique' => ['f'], 'ttl' => null, 'schema' => null], $db->getRules('p'));
    }

    /**
     * @test a write refused before it wrote anything leaves the caches as they are: the next operations load no
     * index again (a refusal costs a check, not a cold start)
     */
    public function aRefusedWriteKeepsTheCaches(): void
    {
        foreach (['single' => ['shardingEnabled' => false], 'sharded' => ['shardSize' => 50]] as $layout => $config) {
            $config += ['cacheMemoryLimit' => 0]; // room for its caches whatever the runner holds
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $rows = [];
            for ($i = 0; $i < 200; $i++) {
                $rows[] = ['email' => "u$i@x", 'n' => $i];
            }
            $db->insert('r', $rows);
            $this->assertSame(['ok' => true], $db->setRules('r', ['unique' => ['email']]));
            // Warm: every index the writes and reads below use is loaded
            $db->insert('r', ['email' => 'warm@x', 'n' => 0]);
            $db->update('r', [['key' => 3], ['inc' => ['n' => 1]]]);
            $this->assertCount(1, $db->find('r', ['email' => 'u7@x']));
            $loads = Testing::get('indexStats')['loads'];
            for ($i = 0; $i < 5; $i++) {
                $this->assertSame(['n' => 0, 'error' => "unique: 'email' already holds \"u{$i}@x\""], $db->insert('r', ['email' => "u$i@x"]), $layout);
                $this->assertSame(['n' => 0, 'error' => "inc: 'email' of record 3 is not a number"], $db->update('r', [['key' => 3], ['inc' => ['email' => 1]]]), $layout);
            }
            $this->assertSame(['n' => 1, 'keys' => [201]], $db->insert('r', ['email' => 'new@x', 'n' => 0]), $layout);
            $this->assertSame(['n' => 1], $db->update('r', [['key' => 3], ['inc' => ['n' => 1]]]), $layout);
            $this->assertCount(1, $db->find('r', ['email' => 'u7@x']), $layout);
            $this->assertSame($loads, Testing::get('indexStats')['loads'], "$layout: no index loaded again");
            $this->assertSame(5, $db->first('r', ['key' => 3])['n'], "$layout: the refused writes changed nothing");
        }
    }

    /**
     * @test docs/ARCHITECTURE.md "What a process knows of a database": a write that ends before it wrote anything
     * leaves the files as they were, so what the process holds of the database is still right and stays, whatever
     * ended the write. Not only a refusal: a database whose rules can't be read takes no write (docs/API.md: every
     * write fails, before its first byte, with FORMAT_DAMAGED). The reads that follow load nothing again.
     */
    public function aWriteThatFailsBeforeItWroteAnythingKeepsTheCaches(): void
    {
        $loads = function (): array {
            return array_intersect_key(Testing::get('indexStats'), ['loads' => 1, 'bodiesRead' => 1, 'pagesRead' => 1, 'replayedLines' => 1]);
        };
        foreach (['single' => ['shardingEnabled' => false], 'sharded' => ['shardSize' => 50]] as $layout => $config) {
            $config += ['cacheMemoryLimit' => 0]; // room for its caches whatever the runner holds
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $rows = [];
            for ($i = 0; $i < 200; $i++) {
                $rows[] = ['email' => "u$i@x", 'n' => $i];
            }
            $db->insert('r', $rows);
            $this->assertSame(['ok' => true], $db->setRules('r', ['unique' => ['email']]));
            $this->assertCount(1, $db->find('r', ['email' => 'u7@x']));
            // The rules file loses its seal; a process that holds nothing of the database opens it
            $rules = $this->dbPath('r', 'gen') . 'rules';
            file_put_contents($rules, substr((string)file_get_contents($rules), 0, -8) . "00000000\n");
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $warm = function () use ($db, $layout): void {
                $this->assertSame([7], array_column($db->find('r', ['email' => 'u7@x']), 'key'), $layout);
                $this->assertSame([150], array_column($db->find('r', ['key' => 150]), 'n'), $layout);
                $this->assertSame(200, $db->count('r'), $layout);
            };
            $warm();
            $warm();
            $before = $loads();
            $state = $this->lockState('r');
            $writes = [
                'insert' => function () use ($db) {
                    return $db->insert('r', ['email' => 'new@x', 'n' => 0]);
                },
                'update' => function () use ($db) {
                    return $db->update('r', [['key' => 3], ['inc' => ['n' => 1]]]);
                },
                'delete' => function () use ($db) {
                    return $db->delete('r', ['key' => 150]);
                },
            ];
            foreach ($writes as $name => $write) {
                try {
                    $answer = $write();
                    $this->fail("$layout: $name answered " . json_encode($answer));
                } catch (\RuntimeException $e) {
                    $this->assertSame(\noneDB::FORMAT_DAMAGED, $e->getCode(), "$layout, $name: " . $e->getMessage());
                }
                $this->assertSame($state, $this->lockState('r'), "$layout: the $name wrote nothing");
                $warm();
                $this->assertSame($before, $loads(), "$layout: after the $name no index was loaded again");
            }
        }

    }
    /**
     * @test An update that gives a record another unique value is checked against the holders of that value: the
     * check reads records, also of the segment the update writes. The key index a process holds serves the check
     * and the write: no update, accepted or refused, loads an index again (it cost a segment's whole checkpoint per
     * update: 0.9 ms against 0.12 ms on 3000 records).
     */
    public function anUpdateOfAUniqueValueLoadsNoIndex(): void
    {
        foreach (['single' => ['shardingEnabled' => false], 'sharded' => ['shardSize' => 50]] as $layout => $config) {
            $config += ['cacheMemoryLimit' => 0]; // room for its caches whatever the runner holds
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $rows = [];
            for ($i = 0; $i < 200; $i++) {
                $rows[] = ['email' => "u$i@x", 'n' => $i];
            }
            $db->insert('r', $rows);
            $this->assertSame(['ok' => true], $db->setRules('r', ['unique' => ['email']]));
            // Warm: every index the writes below use is loaded (an update in each of the shards they touch)
            foreach ([10, 60, 110] as $key) {
                $this->assertSame(['n' => 1], $db->update('r', [['key' => $key], ['set' => ['email' => "warm$key@x"]]]), $layout);
            }
            $this->assertCount(1, $db->find('r', ['email' => 'u7@x']));
            $before = Testing::get('indexStats');
            for ($i = 0; $i < 5; $i++) {
                // accepted: a value nobody holds; a record keeping its own value
                $this->assertSame(['n' => 1], $db->update('r', [['key' => 20 + $i], ['set' => ['email' => "new$i@x"]]]), $layout);
                $this->assertSame(['n' => 1], $db->update('r', [['key' => 70 + $i], ['set' => ['email' => 'u' . (70 + $i) . '@x', 'n' => -1]]]), $layout);
                // refused: the value of a record of the same segment, of another segment, two records given one value
                $this->assertSame(['n' => 0, 'error' => "unique: 'email' already holds \"u1@x\""], $db->update('r', [['key' => 30 + $i], ['set' => ['email' => 'u1@x']]]), $layout);
                $this->assertSame(['n' => 0, 'error' => "unique: 'email' already holds \"u199@x\""], $db->update('r', [['key' => 30 + $i], ['set' => ['email' => 'u199@x']]]), $layout);
                $this->assertSame(['n' => 0, 'error' => "unique: 'email' already holds \"twice$i@x\""], $db->update('r', [['key' => [40, 41]], ['set' => ['email' => "twice$i@x"]]]), $layout);
            }
            $after = Testing::get('indexStats');
            $this->assertSame($before['loads'], $after['loads'], "$layout: no key index loaded again");
            $this->assertSame($before['bodiesDecoded'], $after['bodiesDecoded'], "$layout: no field index read again");
            $this->assertSame(['new4@x', 'u34@x', 'u40@x', 'u41@x'], array_column($db->find('r', ['key' => [24, 34, 40, 41]]), 'email'), "$layout: the records as the accepted writes left them");
            $this->assertSame([24], array_column($db->find('r', ['email' => 'new4@x']), 'key'), $layout);
            $this->assertSame([], $db->find('r', ['email' => 'u24@x']), "$layout: the value the record gave up");
        }
    }
}
