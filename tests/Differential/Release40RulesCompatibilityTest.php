<?php

namespace noneDB\Tests\Differential;

use noneDB\Tests\Support\Formats;

/**
 * What 4.1 added to a database's files, with the released 4.0.0 on the same directory (plan §7, U2 and U3):
 *
 * - Rules. 4.0.0 doesn't know them: it writes records that break them, and the check of the current engine says so
 *   (`rules.violations`, `ok` false: v4.1 SPEC §9.4) until the records are put right. When 4.0.0 switches such a
 *   database to shards the rules are gone, as CHANGES.md warns ("Upgrading from 4.0.0").
 * - A field index of a dotted name. For the current engine the name is a path into nested arrays (docs/QUERY.md
 *   "Field paths": the top-level key of that very name first, else the path) and its index files say `v` 2
 *   (docs/STORAGE_FORMAT.md §6.5); for 4.0.0 it is the name of a top-level key and nothing else. Each engine answers
 *   by its own reading whichever of them made the index, and after the current engine has used it the files say `v`
 *   2 again.
 *
 * The model reads a field name as the engine does whose view is compared (valueOf()).
 */
class Release40RulesCompatibilityTest extends Release40TestCase
{
    private const NONE = ['unique' => [], 'ttl' => null, 'schema' => null];

    /** @var array<string, array|null> the rules of each database as the current engine holds them */
    private $rules = [];
    /** @var array<string, array> what to ask about each database */
    private $ask = [];
    /** @var string|null the engine whose view is compared (null: the current one) */
    private $viewer = null;

    protected static function moreOperations(): string
    {
        return <<<'PHP'
function ($db, $name, $op) {
    switch ($op[0]) {
        case 'rules':
            return ['n' => $db->setRules($name, $op[1])];
        case 'getRules':
            return ['n' => $db->getRules($name)];
        case 'integrity':
            $report = $db->checkIntegrity($name);
            return ['n' => ['ok' => $report['ok'], 'rules' => $report['rules']]];
        case 'refused':
            // ['refused', a record, the message]: an insert the rules refuse
            $answer = $db->insert($name, $op[1]);
            return ['n' => [$answer['n'], $answer['error'] ?? null]];
    }
    throw new \LogicException('no operation ' . $op[0]);
}
PHP;
    }

    protected function probes(string $name): array
    {
        return $this->ask[$name] + ['by' => [], 'box' => [], 'near' => []];
    }

    protected function assertSees(?string $release, array $specs, string $when, array $ops = [], ?array $ask = null): void
    {
        $this->viewer = $release;
        parent::assertSees($release, $specs, $when, $ops, $ask);
    }

    /** The value of a field of a record as the engine reads the name whose view is compared */
    private function valueOf(array $record, string $field, &$has)
    {
        if ($this->viewer === null) {
            return Formats::fieldValue($record, $field, $has); // a path into nested arrays (docs/QUERY.md)
        }
        $has = array_key_exists($field, $record); // 4.0.0: the name of a top-level key
        return $has ? $record[$field] : null;
    }

    protected function expected(string $name, array $probes, bool $sharded): array
    {
        $view = parent::expected($name, $probes, $sharded);
        $records = $this->model[$name];
        ksort($records);
        $view['by'] = [];
        foreach ($probes['by'] as [$field, $value]) {
            $keys = [];
            foreach ($records as $key => $record) {
                $held = $this->valueOf($record, $field, $has);
                if ($has && $held === $value) {
                    $keys[] = $key;
                }
            }
            $view['by'][] = $keys;
        }
        // 4.0.0 knows no rules: its check looks at lines and indexes only
        $view['integrity'] = $this->viewer !== null || $this->report($name)['ok'];
        return $view;
    }

    /**
     * What the check of the current engine says of a database's rules (v4.1 SPEC §9, §9.4): unique: the records
     * after the first holder of each value and those holding an array; schema: the records that break it, the
     * message of the first one in key order; up to ten keys each, ascending
     */
    private function report(string $name): array
    {
        $rules = $this->rules[$name] ?? null;
        if ($rules === null) {
            return ['ok' => true, 'rules' => ['ok' => true, 'file' => 'none', 'violations' => []]];
        }
        $records = $this->model[$name];
        ksort($records);
        $violations = [];
        $broken = [];
        $named = null;
        foreach ($rules['unique'] ?? [] as $field) {
            $holders = [];
            foreach ($records as $key => $record) {
                $value = Formats::fieldValue($record, $field, $has);
                if (!$has || $value === null) {
                    continue;
                }
                $this->assertIsString($value, 'the unique values of the scenario are strings');
                if (isset($holders[$value])) {
                    $broken[$key] = true;
                    $named = $named ?? $field;
                }
                $holders[$value] = true;
            }
        }
        if ($broken !== []) {
            ksort($broken);
            $violations[] = ['rule' => 'unique', 'error' => "unique: '$named' holds a value more than once, or a value that isn't a scalar",
                'violations' => count($broken), 'keys' => array_slice(array_keys($broken), 0, 10)];
        }
        $wrong = [];
        foreach ($rules['schema']['fields'] ?? [] as $field => $constraint) {
            $this->assertSame(['type' => 'int'], $constraint, 'the schema of the scenario asks for ints only');
            foreach ($records as $key => $record) {
                $value = Formats::fieldValue($record, $field, $has);
                if ($has && !is_int($value)) {
                    $wrong[$key] = $field;
                }
            }
        }
        if ($wrong !== []) {
            ksort($wrong);
            $first = array_key_first($wrong);
            $violations[] = ['rule' => 'schema', 'error' => "schema: record $first: '{$wrong[$first]}' must be of type int",
                'violations' => count($wrong), 'keys' => array_slice(array_keys($wrong), 0, 10)];
        }
        return ['ok' => $violations === [], 'rules' => ['ok' => $violations === [], 'file' => 'valid', 'violations' => $violations]];
    }

    protected function applyOther(string $name, array $op)
    {
        switch ($op[0]) {
            case 'rules':
                $this->rules[$name] = $op[1] === [] ? null : $op[1];
                $this->assertTrue($this->report($name)['ok'], 'the scenario sets rules that hold');
                return ['ok' => true];
            case 'getRules':
                return ($this->rules[$name] ?? []) + self::NONE;
            case 'integrity':
                return $this->report($name);
            case 'refused':
                return [0, $op[2]]; // nothing is written, the message says why
        }
        return parent::applyOther($name, $op);
    }

    public static function layouts(): array
    {
        return ['single' => [['shardingEnabled' => false]], 'sharded' => [['shardingEnabled' => true, 'shardSize' => 5]]];
    }

    /**
     * @test U2: 4.0.0 writes into a database that has rules; the check of the current engine lists what breaks them
     * and is not ok; the rules still stand for the current engine's own writes; with the records put right the
     * database is in order again
     * @dataProvider layouts
     */
    public function recordsThat40WroteAgainstTheRulesAreFoundByTheCheck(array $layout): void
    {
        $old = self::release();
        $sharded = $layout['shardingEnabled'];
        $specs = ['u2' => [['secretKey' => self::SECRET, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true] + $layout, $sharded]];
        $this->ask['u2'] = ['by' => [['email', 'e3'], ['email', 'e4'], ['email', 'nobody'], ['n', 100]]];
        $rules = ['unique' => ['email'], 'schema' => ['fields' => ['n' => ['type' => 'int']]]];

        $this->assertSees(null, $specs, 'making the database and its rules', ['u2' => [
            ['insert', array_map(function ($i) {
                return ['email' => "e$i", 'n' => $i];
            }, range(0, 11))],
            ['rules', $rules],
            ['integrity'],
            ['refused', ['email' => 'e3', 'n' => 50], "unique: 'email' already holds \"e3\""],
        ]]);
        clearstatcache();
        $this->assertCount(1, glob($this->testDbDir . '*.ndb4/generations/*/rules'));

        // 4.0.0 knows nothing of the rules: a value a second time by an insert and by an update, a text where the
        // schema wants an int
        $this->assertSees($old, $specs, 'writing what the rules forbid', ['u2' => [
            ['insert', ['email' => 'e3', 'n' => 100]],
            ['insert', ['email' => 'e99', 'n' => 'text']],
            ['update', ['key' => 5], ['email' => 'e4']],
        ]]);
        $this->assertSame([12, 13], array_slice(array_keys($this->model['u2']), -2), 'the keys 4.0.0 gave');

        // The current engine: every record is there, the check says which of them break what
        $found = ['ok' => false, 'rules' => ['ok' => false, 'file' => 'valid', 'violations' => [
            ['rule' => 'unique', 'error' => "unique: 'email' holds a value more than once, or a value that isn't a scalar", 'violations' => 2, 'keys' => [5, 12]],
            ['rule' => 'schema', 'error' => "schema: record 13: 'n' must be of type int", 'violations' => 1, 'keys' => [13]],
        ]]];
        $this->assertSame($found, $this->report('u2'), 'the model of the check, against the numbers worked out by hand');
        $this->assertSees(null, $specs, 'checking what 4.0.0 wrote', ['u2' => [
            ['integrity'],
            // the rules stand for this engine's writes: a third holder is refused, a record that breaks no rule is
            // written, also one of those 4.0.0 left when the value that breaks the rule isn't touched
            ['refused', ['email' => 'e3', 'n' => 51], "unique: 'email' already holds \"e3\""],
            ['refused', ['email' => 'e98', 'n' => 'text'], "schema: record #0: 'n' must be of type int"],
            ['insert', ['email' => 'e14', 'n' => 14]],
            ['update', ['key' => 12], ['n' => 101]],
            ['integrity'],
        ]]);

        // Put right: one holder gets another value, the other record goes, the text becomes an int
        $this->assertSees(null, $specs, 'putting the records right', ['u2' => [
            ['update', ['key' => 5], ['email' => 'e5']],
            ['delete', ['key' => 12]],
            ['update', ['key' => 13], ['n' => 13]],
            ['integrity'],
        ]]);
        $this->assertSame(['ok' => true, 'rules' => ['ok' => true, 'file' => 'valid', 'violations' => []]], $this->report('u2'));
        $this->assertSees($old, $specs, 'reading it again');
    }

    /**
     * @test CHANGES.md "Upgrading from 4.0.0": 4.0.0 "would ... switch the database to shards without its rules
     * file". After such a switch the database has no rules: the current engine says so (it does not go on applying
     * rules it remembers from the generation before), and its check is ok with `file` none
     */
    public function aSwitchToShardsBy40LeavesTheRulesBehind(): void
    {
        $old = self::release();
        $config = ['secretKey' => self::SECRET, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true, 'shardingEnabled' => true, 'shardSize' => 10];
        $this->ask['sw'] = ['by' => [['email', 'e3'], ['email', 'e7']]];
        $this->assertSees(null, ['sw' => [$config, false]], 'making the database and its rules', ['sw' => [
            ['insert', array_map(function ($i) {
                return ['email' => "e$i", 'n' => $i];
            }, range(0, 5))],
            ['rules', ['unique' => ['email']]],
            ['getRules'],
            ['integrity'],
        ]]);
        // 4.0.0 gives the tenth key: the database switches to shards, in a generation 4.0.0 makes
        $this->assertSees($old, ['sw' => [$config, true]], 'writing past the shard size', ['sw' => [
            ['insert', array_map(function ($i) {
                return ['email' => "e$i", 'n' => $i];
            }, range(6, 10))],
        ]]);
        clearstatcache();
        $this->assertSame([], glob($this->testDbDir . '*.ndb4/generations/*/rules'), 'the generation 4.0.0 made has no rules file');
        $this->rules['sw'] = null; // what the documents say of such a switch
        $this->assertSees(null, ['sw' => [$config, true]], 'reading after the switch of 4.0.0', ['sw' => [
            ['getRules'],
            ['integrity'],
            ['insert', ['email' => 'e3', 'n' => 99]], // no rule refuses it
        ]]);
    }

    public static function indexMakers(): array
    {
        $cases = [];
        foreach (self::layouts() as $name => [$layout]) {
            $cases["$name, the index made by the current engine"] = [$layout, false];
            $cases["$name, the index made by 4.0.0"] = [$layout, true];
        }
        return $cases;
    }

    /** `v` of every index file of a field under a directory: [file => v] */
    private function versionsOf(string $field): array
    {
        clearstatcache();
        $versions = [];
        foreach (array_merge(glob($this->testDbDir . '*.ndb4/generations/*/indexes/*.fx'), glob($this->testDbDir . '*.ndb4/generations/*/indexes/*.gfx')) as $file) {
            $header = json_decode((string)strtok((string)file_get_contents($file), "\n"), true);
            if (($header['field'] ?? null) === $field) {
                $versions[basename($file)] = $header['v'];
            }
        }
        ksort($versions);
        return $versions;
    }

    /**
     * @test U3: a field index of a dotted name, made by either engine. The current engine reads the name as a path
     * (and as the top-level key of that very name first), 4.0.0 as a top-level key only: each answers by its own
     * reading, turn after turn, and once the current engine has used the index its files say `v` 2
     * @dataProvider indexMakers
     */
    public function aFieldIndexOfADottedNameServesBothEngines(array $layout, bool $madeBy40): void
    {
        $old = self::release();
        $sharded = $layout['shardingEnabled'];
        $specs = ['u3' => [['secretKey' => self::SECRET, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true] + $layout, $sharded]];
        $field = 'address.city';
        $this->ask['u3'] = ['by' => [[$field, 'c0'], [$field, 'c1'], [$field, 'c2'], [$field, 'nowhere'], ['name', 'n3']]];
        $records = [];
        foreach (range(0, 11) as $i) {
            $records[] = ['name' => "n$i", 'address' => ['city' => 'c' . ($i % 3), 'zip' => $i]]; // nested
        }
        foreach (range(12, 14) as $i) {
            $records[] = ['name' => "n$i", $field => 'c0']; // a top-level key of that very name
        }
        $records[] = ['name' => 'n15', $field => 'c1', 'address' => ['city' => 'c2']]; // both: the top-level key counts
        $records[] = ['name' => 'n16', 'address' => ['city' => ['c0']]]; // an array: no value of the index
        $records[] = ['name' => 'n17', 'address' => 'c0']; // no such path

        $maker = $madeBy40 ? $old : null;
        $this->assertSees($maker, $specs, 'making the database and the index', ['u3' => [['insert', $records], ['fieldIndex', $field]]]);
        $made = $this->versionsOf($field);
        $this->assertNotSame([], $made, 'the index has files');
        $this->assertSame($madeBy40 ? [1] : [2], array_values(array_unique($made)), 'what the maker writes');
        // by the model, worked out by hand for the first turn: the two readings differ
        $this->viewer = null;
        $this->assertSame([[0, 3, 6, 9, 12, 13, 14], [1, 4, 7, 10, 15], [2, 5, 8, 11], [], [3]], $this->expected('u3', $this->probes('u3'), $sharded)['by']);
        $this->viewer = $old;
        $this->assertSame([[12, 13, 14], [15], [], [], [3]], $this->expected('u3', $this->probes('u3'), $sharded)['by']);

        foreach ([1, 2] as $turn) {
            $other = $madeBy40 ? null : $old;
            foreach ([$other, $maker] as $engine) {
                $who = $engine === null ? 'the current engine' : '4.0.0';
                $this->assertSees($engine, $specs, "$who reading, turn $turn");
                if ($engine === null) {
                    $files = $this->versionsOf($field);
                    $this->assertNotSame([], $files);
                    $this->assertSame([2], array_values(array_unique($files)), "turn $turn: v 2 once the current engine has used the index");
                }
                $base = $this->next['u3'];
                $this->assertSees($engine, $specs, "$who writing, turn $turn", ['u3' => [
                    ['insert', [['name' => "n$base", 'address' => ['city' => 'c1', 'zip' => $base]], ['name' => 'n' . ($base + 1), $field => 'c2']]],
                    ['update', ['key' => 12 + $turn], [$field => "c$turn" . ($engine === null ? 'x' : 'y')]], // a record with the top-level key
                    ['update', ['key' => $turn], ['address' => ['city' => 'c0', 'zip' => 100 * $turn + ($engine === null ? 1 : 2)]]],
                    ['delete', ['key' => 5 + 3 * $turn + ($engine === null ? 0 : 1)]],
                ]]);
            }
        }
        $this->assertSees(null, $specs, 'the current engine at the end');
        $this->assertSame([2], array_values(array_unique($this->versionsOf($field))));
    }
}
