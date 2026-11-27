<?php

namespace noneDB\Tests\Differential;

use noneDB\Tests\RegressionTestCase;

/**
 * Model-based differential testing of the v4.1 writes and filters (v4.1 SPEC §1-§6): random update operators on
 * paths, upserts, increments, bulkWrite(), findOneAndUpdate()/findOneAndDelete(), and filters with the new operators,
 * $or/$and/$nor and paths, run against noneDB and against an independent model written here with plain PHP arrays
 * from the SPEC (it never calls noneDB code). After every operation the answer, and regularly the whole contents,
 * must be identical. A refused write must change nothing and name a record that refuses it.
 *
 * Keys: a refused write in the sharded layout may leave keys it reserved unused (API.md "A write that throws or is
 * refused"); the model then accepts a later first key within that slack, never an earlier one.
 */
class WriteOperatorsFuzzTest extends RegressionTestCase
{
    /** @var array<int, array> key => record (without "key") */
    private $model = [];
    /** @var int the lowest key the next insert may get */
    private $nextKey = 0;
    /** @var int keys refused writes may have used up (sharded layout) */
    private $slack = 0;
    /** @var bool the database may be sharded (keys a refused write reserved stay used) */
    private $mayShard = false;

    private const OPERATORS = ['set', 'unset', 'rename', 'inc', 'mul', 'min', 'max', 'push', 'addToSet', 'pull', 'pop'];

    // ------------------------------------------------------------------
    // Paths (SPEC §1)
    // ------------------------------------------------------------------

    /** The segments of a dotted name, or null when it is only a top-level name */
    private static function segments(string $name): ?array
    {
        if (strpos($name, '.') === false) {
            return null;
        }
        $segments = explode('.', $name);
        return in_array('', $segments, true) ? null : $segments;
    }

    private static function resolve(array $record, string $name, ?bool &$found = null)
    {
        $found = false;
        if (array_key_exists($name, $record)) {
            $found = true;
            return $record[$name];
        }
        $segments = self::segments($name);
        if ($segments === null) {
            return null;
        }
        $node = $record;
        foreach ($segments as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }
        $found = true;
        return $node;
    }

    /** @throws \DomainException the refusal message */
    private static function write(array $record, string $name, $value, string $label): array
    {
        $segments = array_key_exists($name, $record) ? null : self::segments($name);
        if ($segments === null) {
            $record[$name] = $value;
            return $record;
        }
        return self::writeAt($record, $segments, 0, $value, $name, $label);
    }

    private static function writeAt(array $node, array $segments, int $i, $value, string $name, string $label): array
    {
        $segment = $segments[$i];
        if ($node !== [] && array_is_list($node)) {
            if (preg_match('/^(0|[1-9][0-9]*)$/', $segment) !== 1 || (int)$segment > count($node)) {
                throw new \DomainException("cannot set '$name' of $label: '" . implode('.', array_slice($segments, 0, $i)) . "' is a list");
            }
        }
        if ($i === count($segments) - 1) {
            $node[$segment] = $value;
            return $node;
        }
        if (!array_key_exists($segment, $node)) {
            $node[$segment] = [];
        } elseif (!is_array($node[$segment])) {
            throw new \DomainException("cannot set '$name' of $label: '" . implode('.', array_slice($segments, 0, $i + 1)) . "' is not an object");
        }
        $node[$segment] = self::writeAt($node[$segment], $segments, $i + 1, $value, $name, $label);
        return $node;
    }

    private static function remove(array $record, string $name): array
    {
        if (array_key_exists($name, $record)) {
            unset($record[$name]);
            return $record;
        }
        $segments = self::segments($name);
        return $segments === null ? $record : self::removeAt($record, $segments, 0);
    }

    private static function removeAt(array $node, array $segments, int $i): array
    {
        $segment = $segments[$i];
        if (!array_key_exists($segment, $node)) {
            return $node;
        }
        if ($i === count($segments) - 1) {
            if (array_is_list($node)) {
                $node[$segment] = null; // a list keeps its length
            } else {
                unset($node[$segment]);
            }
            return $node;
        }
        if (is_array($node[$segment])) {
            $node[$segment] = self::removeAt($node[$segment], $segments, $i + 1);
        }
        return $node;
    }

    // ------------------------------------------------------------------
    // Values: ordering comparison, the total sort order, types
    // ------------------------------------------------------------------

    private static function cmp($a, $b): ?int
    {
        foreach ([$a, $b] as $v) {
            if ($v === null || is_bool($v) || is_array($v)) {
                return null;
            }
        }
        $na = is_int($a) || is_float($a) || (is_string($a) && is_numeric($a));
        $nb = is_int($b) || is_float($b) || (is_string($b) && is_numeric($b));
        if ($na && $nb) {
            return ($a + 0) <=> ($b + 0);
        }
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) <=> 0;
        }
        return null;
    }

    // null < bool < numbers < numeric strings (by number) < other strings (bytes) < arrays
    private static function sortRank($v): int
    {
        if ($v === null) {
            return 0;
        }
        if (is_bool($v)) {
            return 1;
        }
        if (is_int($v) || is_float($v)) {
            return 2;
        }
        if (is_string($v) && is_numeric(rtrim($v, " \t\n\r\v\f"))) {
            return 3;
        }
        if (is_string($v)) {
            return 4;
        }
        return 5;
    }

    private static function sortCompare($a, $b): int
    {
        $ra = self::sortRank($a);
        $rb = self::sortRank($b);
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        if ($ra === 3) {
            return (rtrim($a, " \t\n\r\v\f") + 0) <=> (rtrim($b, " \t\n\r\v\f") + 0);
        }
        if ($ra === 4) {
            return strcmp($a, $b) <=> 0;
        }
        if ($ra === 5) {
            return strcmp(json_encode($a), json_encode($b)) <=> 0;
        }
        return $a <=> $b;
    }

    private static function hasType($v, string $type): bool
    {
        switch ($type) {
            case 'string': return is_string($v);
            case 'int': return is_int($v);
            case 'float': return is_float($v);
            case 'number': return is_int($v) || is_float($v);
            case 'bool': return is_bool($v);
            case 'null': return $v === null;
            case 'array': return is_array($v) && ($v === [] || array_is_list($v));
            case 'object': return is_array($v) && ($v === [] || !array_is_list($v));
        }
        throw new \LogicException($type);
    }

    // ------------------------------------------------------------------
    // Filters (SPEC §2)
    // ------------------------------------------------------------------

    private static function isSpec($value): bool
    {
        if (!is_array($value) || $value === []) {
            return false;
        }
        foreach (array_keys($value) as $k) {
            if (!is_string($k) || $k === '' || $k[0] !== '$') {
                return false;
            }
        }
        return true;
    }

    private static function keyList($value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [$value] as $v) {
            if (is_int($v) && $v >= 0) {
                $k = $v;
            } elseif (is_string($v) && preg_match('/^(0|[1-9][0-9]*)$/', $v)) {
                $k = (int)$v;
            } else {
                continue;
            }
            if (!in_array($k, $out, true)) {
                $out[] = $k;
            }
        }
        return $out;
    }

    private static function holds(bool $found, $v, string $op, $operand): bool
    {
        switch ($op) {
            case '$eq': return $found && $v === $operand;
            case '$ne': return !$found || $v !== $operand;
            case '$gt': $c = $found ? self::cmp($v, $operand) : null;
                return $c !== null && $c > 0;
            case '$gte': $c = $found ? self::cmp($v, $operand) : null;
                return $c !== null && $c >= 0;
            case '$lt': $c = $found ? self::cmp($v, $operand) : null;
                return $c !== null && $c < 0;
            case '$lte': $c = $found ? self::cmp($v, $operand) : null;
                return $c !== null && $c <= 0;
            case '$in': return $found && in_array($v, $operand, true);
            case '$nin': return !$found || !in_array($v, $operand, true);
            case '$exists': return $operand ? $found : !$found;
            case '$all':
                if (!$found || !is_array($v) || $operand === []) {
                    return false;
                }
                foreach ($operand as $item) {
                    if (!in_array($item, $v, true)) {
                        return false;
                    }
                }
                return true;
            case '$size': return $found && is_array($v) && count($v) === $operand;
            case '$elemMatch':
                if (!$found || !is_array($v)) {
                    return false;
                }
                foreach ($v as $element) {
                    $all = true;
                    foreach ($operand as $o => $x) {
                        if (!self::holds(true, $element, $o, $x)) {
                            $all = false;
                            break;
                        }
                    }
                    if ($all) {
                        return true;
                    }
                }
                return false;
            case '$type':
                if (!$found) {
                    return false;
                }
                foreach ((array)$operand as $type) {
                    if (self::hasType($v, $type)) {
                        return true;
                    }
                }
                return false;
            case '$mod':
                if (is_float($v) && is_finite($v) && $v >= -9.2233720368547758E18 && $v < 9.2233720368547758E18) {
                    $v = (int)$v;
                }
                return $found && is_int($v) && ($operand[0] === -1 ? 0 : $v % $operand[0]) === $operand[1];
            case '$not':
                foreach ($operand as $o => $x) {
                    if (!self::holds($found, $v, $o, $x)) {
                        return true;
                    }
                }
                return false;
        }
        throw new \LogicException($op);
    }

    private static function matchesModel(int $key, array $record, array $filter): bool
    {
        foreach ($filter as $field => $value) {
            $field = (string)$field;
            if ($field === '$or' || $field === '$and' || $field === '$nor') {
                $hits = 0;
                foreach ($value as $sub) {
                    $hits += self::matchesModel($key, $record, $sub) ? 1 : 0;
                }
                $ok = $field === '$or' ? $hits > 0 : ($field === '$and' ? $hits === count($value) : $hits === 0);
                if (!$ok) {
                    return false;
                }
            } elseif ($field === 'key') {
                if (self::isSpec($value)) {
                    foreach ($value as $op => $operand) {
                        if (!self::holds(true, $key, $op, $operand)) {
                            return false;
                        }
                    }
                } elseif (!in_array($key, self::keyList($value), true)) {
                    return false;
                }
            } else {
                $v = self::resolve($record, $field, $found);
                if (self::isSpec($value)) {
                    foreach ($value as $op => $operand) {
                        if (!self::holds($found, $v, $op, $operand)) {
                            return false;
                        }
                    }
                } elseif (!$found || $v !== $value) {
                    return false;
                }
            }
        }
        return true;
    }

    /** key => record of the matches: in the order of a top-level key list, else ascending */
    private function select(array $filter): array
    {
        if (array_key_exists('key', $filter) && !self::isSpec($filter['key'])) {
            $candidates = self::keyList($filter['key']);
        } else {
            $candidates = array_keys($this->model);
            sort($candidates);
        }
        $out = [];
        foreach ($candidates as $k) {
            if (array_key_exists($k, $this->model) && self::matchesModel($k, $this->model[$k], $filter)) {
                $out[$k] = $this->model[$k];
            }
        }
        return $out;
    }

    private static function withKey(array $record, int $key): array
    {
        $record['key'] = $key;
        return $record;
    }

    private static function withKeys(array $records): array
    {
        $out = [];
        foreach ($records as $k => $r) {
            $out[] = self::withKey($r, $k);
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Update operators (SPEC §3) and upserts (SPEC §4)
    // ------------------------------------------------------------------

    private static function isList($v): bool
    {
        return is_array($v) && ($v === [] || array_is_list($v));
    }

    /** @throws \DomainException the refusal message */
    private static function apply(array $record, array $ops, string $label): array
    {
        foreach (self::OPERATORS as $op) {
            if (!isset($ops[$op])) {
                continue;
            }
            if ($op === 'unset') {
                foreach ($ops['unset'] as $path) {
                    $record = self::remove($record, $path);
                }
                continue;
            }
            foreach ($ops[$op] as $path => $operand) {
                $path = (string)$path;
                $current = self::resolve($record, $path, $found);
                switch ($op) {
                    case 'set':
                        $record = self::write($record, $path, $operand, $label);
                        break;
                    case 'rename':
                        if ($found) {
                            $record = self::write(self::remove($record, $path), $operand, $current, $label);
                        }
                        break;
                    case 'inc':
                    case 'mul':
                        if (!$found) {
                            $new = $op === 'inc' ? $operand : (is_int($operand) ? 0 : 0.0);
                        } else {
                            if (!is_int($current) && !is_float($current)) {
                                throw new \DomainException("$op: '$path' of $label is not a number");
                            }
                            $new = $op === 'inc' ? $current + $operand : $current * $operand;
                            if (is_int($current) && is_int($operand) && !is_int($new)) {
                                throw new \DomainException("$op: '$path' of $label overflows");
                            }
                            if (is_float($new) && !is_finite($new)) {
                                throw new \DomainException("$op: '$path' of $label is not finite");
                            }
                        }
                        $record = self::write($record, $path, $new, $label);
                        break;
                    case 'min':
                    case 'max':
                        if (!$found || ($op === 'min' ? self::sortCompare($operand, $current) < 0 : self::sortCompare($operand, $current) > 0)) {
                            $record = self::write($record, $path, $operand, $label);
                        }
                        break;
                    case 'push':
                    case 'addToSet':
                        $each = is_array($operand) && array_key_exists('$each', $operand);
                        $values = $each ? $operand['$each'] : [$operand];
                        $slice = $each && array_key_exists('$slice', $operand) ? $operand['$slice'] : null;
                        if ($found && !self::isList($current)) {
                            throw new \DomainException("$op: '$path' of $label is not a list");
                        }
                        $list = $found ? $current : [];
                        foreach ($values as $value) {
                            if ($op === 'push' || !in_array($value, $list, true)) {
                                $list[] = $value;
                            }
                        }
                        if ($slice !== null) {
                            $list = $slice >= 0 ? array_slice($list, 0, $slice) : array_slice($list, $slice);
                        }
                        $record = self::write($record, $path, $list, $label);
                        break;
                    case 'pull':
                        if ($found) {
                            if (!self::isList($current)) {
                                throw new \DomainException("pull: '$path' of $label is not a list");
                            }
                            $gone = is_array($operand) && array_key_exists('$in', $operand) ? $operand['$in'] : [$operand];
                            $kept = [];
                            foreach ($current as $value) {
                                if (!in_array($value, $gone, true)) {
                                    $kept[] = $value;
                                }
                            }
                            $record = self::write($record, $path, $kept, $label);
                        }
                        break;
                    case 'pop':
                        if ($found) {
                            if (!self::isList($current)) {
                                throw new \DomainException("pop: '$path' of $label is not a list");
                            }
                            if ($current !== []) {
                                if ($operand === 1) {
                                    array_pop($current);
                                } else {
                                    array_shift($current);
                                }
                                $record = self::write($record, $path, $current, $label);
                            }
                        }
                        break;
                }
            }
        }
        return $record;
    }

    /** The record an upsert inserts: the filter's equalities ($and's too), setOnInsert, the operators */
    private static function upsertRecord(array $filter, array $ops): array
    {
        $record = self::equalities([], $filter);
        foreach ($ops['setOnInsert'] ?? [] as $path => $value) {
            $record = self::write($record, (string)$path, $value, 'the new record');
        }
        $record = self::apply($record, $ops, 'the new record');
        if ($record === []) {
            throw new \DomainException('upsert would insert an empty record');
        }
        return $record;
    }

    /** A filter that names "key" at its top or in $and: an upsert can't choose a key (SPEC §4) */
    private static function namesKey(array $filter): bool
    {
        foreach ($filter as $field => $value) {
            if ((string)$field === 'key') {
                return true;
            }
            if ((string)$field === '$and') {
                foreach ($value as $sub) {
                    if (self::namesKey($sub)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private static function equalities(array $record, array $filter): array
    {
        foreach ($filter as $field => $value) {
            $field = (string)$field;
            if ($field === '$and') {
                foreach ($value as $sub) {
                    $record = self::equalities($record, $sub);
                }
            } elseif ($field === '$or' || $field === '$nor') {
                continue;
            } elseif (self::isSpec($value)) {
                if (array_key_exists('$eq', $value)) {
                    $record = self::write($record, $field, $value['$eq'], 'the new record');
                }
            } else {
                $record = self::write($record, $field, $value, 'the new record');
            }
        }
        return $record;
    }

    /**
     * An update of the model: ['n' => ...] (+ 'upserted'), or ['error' => [the possible messages]]; the new model
     * and the inserted record's key (relative: the record goes at $this->nextKey) in $after
     */
    private function update(array $model, array $filter, array $ops, bool $upsert, ?array &$after, ?array &$inserted): array
    {
        $after = $model;
        $inserted = null;
        if ($upsert && self::namesKey($filter)) {
            return ['error' => ['upsert filter cannot contain key']];
        }
        $saved = $this->model;
        $this->model = $model;
        $matches = $this->select($filter);
        $this->model = $saved;
        $errors = [];
        foreach ($matches as $k => $record) {
            try {
                $after[$k] = self::apply($record, $ops, "record $k");
            } catch (\DomainException $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($errors !== []) {
            $after = $model;
            return ['error' => $errors];
        }
        if ($matches !== [] || !$upsert) {
            return ['n' => count($matches)];
        }
        try {
            $record = self::upsertRecord($filter, $ops);
        } catch (\DomainException $e) {
            return ['error' => [$e->getMessage()]];
        }
        $inserted = $record;
        return ['n' => 0, 'upserted' => true];
    }

    // ------------------------------------------------------------------
    // Keys
    // ------------------------------------------------------------------

    /** The first key a write got: within the slack refused writes left */
    private function takeKey(int $first, string $ctx): void
    {
        $this->assertGreaterThanOrEqual($this->nextKey, $first, "$ctx: a key handed out before");
        $this->assertLessThanOrEqual($this->nextKey + $this->slack, $first, "$ctx: keys skipped beyond the refused writes");
        $this->nextKey = $first;
        $this->slack = 0;
    }

    private function refusedKeys(int $count): void
    {
        if ($this->mayShard) {
            $this->slack += $count;
        }
    }

    // ------------------------------------------------------------------
    // Random generators
    // ------------------------------------------------------------------

    private static function pick(array $values)
    {
        return $values[mt_rand(0, count($values) - 1)];
    }

    private function randValue(string $field)
    {
        switch ($field) {
            case 'a': return self::pick([0, 1, 2, -3, 2.5, '7', 'x', null, PHP_INT_MAX - 1, true]);
            case 'n': return self::pick([['x' => 1, 'y' => 'p'], ['x' => 2.5], ['y' => 'q'], [], 5, 'str', ['x' => ['z' => 1]]]);
            case 't': return self::pick([['a', 'b'], ['b'], [], [1, 'a', 1], 'x', ['k' => 'v']]);
            default: return self::pick(['p', 'q', true, null]);
        }
    }

    private function randRecord(): array
    {
        $record = [];
        foreach (['a', 'n', 't', 'b'] as $field) {
            if (mt_rand(0, 3) > 0) {
                $record[$field] = $this->randValue($field);
            }
        }
        if (mt_rand(0, 7) === 0) {
            $record['n.x'] = 9; // a top-level name with a dot: read and written as that name
        }
        return $record === [] ? ['a' => 0] : $record;
    }

    private function randCondition(): array
    {
        $keys = array_keys($this->model);
        $someKey = $keys === [] ? 0 : self::pick($keys);
        $conditions = [
            ['a', $this->randValue('a')], ['a', ['$gt' => 1]], ['a', ['$type' => self::pick(['int', 'number', 'string', ['bool', 'null']])]],
            ['a', ['$mod' => [2, 0]]], ['a', ['$mod' => [-1, 0]]], ['a', ['$not' => ['$lte' => 1]]], ['a', ['$in' => [0, '7', null]]],
            ['n.x', self::pick([1, 2.5, 9, 3])], ['n.x', ['$gte' => 2]], ['n.x', ['$exists' => (bool)mt_rand(0, 1)]], ['n.x', ['$not' => ['$gte' => 2]]],
            ['n.y', 'p'], ['n', ['$type' => 'object']], ['n.x.z', 1],
            ['t', ['$all' => self::pick([['a'], ['a', 'b'], []])]], ['t', ['$size' => mt_rand(0, 3)]], ['t', ['$elemMatch' => ['$in' => ['b', 1]]]],
            ['t.0', self::pick(['a', 'b', 1])], ['t', ['$type' => 'array']],
            ['b', $this->randValue('b')], ['b', ['$ne' => 'p']],
            ['key', ['$gte' => $someKey]],
        ];
        return self::pick($conditions);
    }

    /** A filter: up to two conditions on distinct fields, sometimes in $or / $and / $nor; a key list for find() */
    private function randFilter(bool $keyList = false): array
    {
        $filter = [];
        for ($i = mt_rand(0, 2); $i > 0; $i--) {
            [$field, $value] = $this->randCondition();
            $filter[$field] = $value;
        }
        $logical = mt_rand(0, 5);
        if ($logical < 3) {
            $name = ['$or', '$and', '$nor'][$logical];
            $subs = [];
            for ($i = mt_rand(1, 2); $i > 0; $i--) {
                [$field, $value] = $this->randCondition();
                $subs[] = [$field => $value];
            }
            $filter[$name] = $subs;
        }
        if ($keyList && mt_rand(0, 5) === 0) {
            $keys = array_keys($this->model);
            $filter['key'] = $keys === [] ? [0] : [self::pick($keys), mt_rand(0, $this->nextKey + 1)];
        }
        return $filter;
    }

    /** Update operators on paths that don't conflict (SPEC §3: one path once, no path inside another) */
    private function randOps(bool $upsert): array
    {
        $pool = [
            ['set', 'a', fn () => $this->randValue('a')], ['set', 'n.x', fn () => self::pick([3, 'w', ['z' => 2]])], ['set', 'n.y', fn () => 'z'],
            ['set', 't.0', fn () => 'w'], ['set', 't.3', fn () => 'w'], ['set', 'b', fn () => $this->randValue('b')], ['set', 'n.x.z', fn () => 7],
            ['unset', 'a', null], ['unset', 'n.y', null], ['unset', 't.1', null], ['unset', 'n.x', null],
            ['rename', 'b', fn () => 'c'], ['rename', 'c', fn () => 'b'],
            ['inc', 'a', fn () => self::pick([1, -2, 0.5, PHP_INT_MAX])], ['inc', 'n.x', fn () => self::pick([1, 1.5])],
            ['mul', 'a', fn () => self::pick([2, 0.5, -1, PHP_INT_MAX])],
            ['min', 'a', fn () => self::pick([0, 'm', 1.5, null])], ['max', 'a', fn () => self::pick([3, 'zz', false])],
            ['push', 't', fn () => self::pick(['c', ['$each' => ['c', 'd'], '$slice' => self::pick([-2, 1, 0])]])],
            ['addToSet', 't', fn () => self::pick(['a', ['$each' => ['a', 'e', 'e']]])],
            ['pull', 't', fn () => self::pick(['a', ['$in' => ['b', 1]]])],
            ['pop', 't', fn () => self::pick([1, -1])],
        ];
        $ops = [];
        $paths = [];
        for ($i = mt_rand(1, 3); $i > 0; $i--) {
            [$op, $path, $operand] = self::pick($pool);
            $value = $operand === null ? null : $operand();
            $touched = $op === 'rename' ? [$path, $value] : [$path];
            foreach ($touched as $p) {
                foreach ($paths as $q) {
                    if ($p === $q || strpos($p, "$q.") === 0 || strpos($q, "$p.") === 0) {
                        continue 3;
                    }
                }
            }
            array_push($paths, ...$touched);
            if ($op === 'unset') {
                $ops['unset'][] = $path;
            } else {
                $ops[$op][$path] = $value;
            }
        }
        if ($upsert && mt_rand(0, 1) === 0) {
            $ops['setOnInsert'] = ['s' => 1];
        }
        return $ops;
    }

    // ------------------------------------------------------------------
    // Driver
    // ------------------------------------------------------------------

    private function fuzz(string $name, array $config, int $ops, int $seed, array $indexes = [], bool $twoInstances = false): void
    {
        mt_srand($seed);
        $this->model = [];
        $this->nextKey = 0;
        $this->slack = 0;
        $this->mayShard = isset($config['shardSize']);
        $instances = [$this->db($config)];
        if ($twoInstances) {
            \noneDB::disableStaticCache();
            $instances[] = $this->db($config);
        }
        $instances[0]->insert($name, ['a' => 0]);
        $this->model[$this->nextKey++] = ['a' => 0];
        foreach ($indexes as $field) {
            $instances[0]->createFieldIndex($name, $field);
        }
        $buffered = !empty($config['bufferEnabled']);

        for ($op = 0; $op < $ops; $op++) {
            $db = $instances[$op % count($instances)];
            $kind = mt_rand(0, 9);
            $ctx = "seed=$seed op=$op kind=$kind";
            if ($kind <= 1) {
                $records = [];
                for ($i = mt_rand(1, 3); $i > 0; $i--) {
                    $records[] = $this->randRecord();
                }
                $r = $db->insert($name, count($records) === 1 ? $records[0] : $records);
                if ($buffered) {
                    $this->assertSame(['n' => count($records)], $r, $ctx);
                } else {
                    $this->assertSame(['n', 'keys'], array_keys($r), $ctx);
                    $this->takeKey($r['keys'][0], $ctx);
                    $this->assertSame(range($this->nextKey, $this->nextKey + count($records) - 1), $r['keys'], "$ctx: consecutive keys");
                }
                foreach ($records as $record) {
                    $this->model[$this->nextKey++] = $record;
                }
            } elseif ($kind <= 3) {
                $upsert = mt_rand(0, 2) === 0;
                $filter = $this->randFilter();
                if ($upsert && mt_rand(0, 9) === 0) {
                    $filter['key'] = 0;
                }
                $opsSpec = $this->randOps($upsert);
                $expected = $this->update($this->model, $filter, $opsSpec, $upsert, $after, $inserted);
                $r = $upsert ? $db->update($name, [$filter, $opsSpec], ['upsert' => true]) : $db->update($name, [$filter, $opsSpec]);
                $this->checkWrite($r, $expected, $after, $inserted, "$ctx update " . json_encode([$filter, $opsSpec, $upsert]));
            } elseif ($kind === 4) {
                $filter = $this->randFilter();
                $field = self::pick(['a', 'n.x']);
                $by = self::pick([1, -1, 2.5]);
                $decrement = mt_rand(0, 1) === 1;
                $expected = $this->update($this->model, $filter, ['inc' => [$field => $decrement ? -$by : $by]], false, $after, $inserted);
                $r = $decrement ? $db->decrement($name, $filter, $field, $by) : $db->increment($name, $filter, $field, $by);
                $this->checkWrite($r, $expected, $after, $inserted, "$ctx increment " . json_encode([$filter, $field, $by, $decrement]));
            } elseif ($kind === 5) {
                $this->bulk($db, $name, $ctx);
            } elseif ($kind === 6) {
                $this->findOne($db, $name, $ctx);
            } elseif ($kind <= 8) {
                $filter = $this->randFilter(true);
                $this->assertSame(self::withKeys($this->select($filter)), $db->find($name, $filter), "$ctx find " . json_encode($filter));
                $this->assertSame(count($this->select($filter)), $db->count($name, $filter), "$ctx count " . json_encode($filter));
                if (!array_key_exists('key', $filter) && $filter !== []) {
                    $this->assertSame(self::withKeys($this->select($filter)), $db->query($name)->where($filter)->get(), "$ctx query " . json_encode($filter));
                }
            } else {
                $filter = $this->randFilter() ?: ['b' => 'q']; // never every record: the runs keep their data
                $expected = $this->select($filter);
                $this->assertSame(['n' => count($expected)], $db->delete($name, $filter), "$ctx delete " . json_encode($filter));
                foreach (array_keys($expected) as $k) {
                    unset($this->model[$k]);
                }
            }
            if ($op % 20 === 0 || $op === $ops - 1) {
                $this->assertSame(self::withKeys($this->select([])), $db->find($name, 0), "$ctx full contents");
            }
        }

        \noneDB::enableStaticCache();
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame(self::withKeys($this->select([])), $db->find($name, 0), "seed=$seed final");
        $report = $db->checkIntegrity($name);
        $this->assertTrue($report['ok'], "seed=$seed integrity: " . json_encode($report));
        $r = $db->insert($name, ['after' => true]);
        if ($buffered) {
            $this->assertSame(['n' => 1], $r);
            $db->flush($name);
            $r['keys'] = [$db->first($name, ['after' => true])['key']];
        }
        $this->takeKey($r['keys'][0], "seed=$seed no key reused");
    }

    /** A write's answer against the model's; then the model takes the write's effect */
    private function checkWrite(array $r, array $expected, array $after, ?array $inserted, string $ctx): void
    {
        if (isset($expected['error'])) {
            $this->assertSame(['n', 'error'], array_keys($r), "$ctx: refused\n" . json_encode($r));
            $this->assertSame(0, $r['n'], $ctx);
            $this->assertContains($r['error'], $expected['error'], $ctx);
            return; // nothing changed: the next full check says so
        }
        if ($inserted !== null) {
            $this->assertSame(['n', 'upserted'], array_keys($r), "$ctx\n" . json_encode($r));
            $this->assertSame(0, $r['n'], $ctx);
            $this->takeKey($r['upserted'], $ctx);
            $after[$this->nextKey++] = $inserted;
        } else {
            $this->assertSame($expected, $r, $ctx);
        }
        $this->model = $after;
    }

    /** bulkWrite(): its entries in order on the model; the first refusal undoes them all */
    private function bulk(\noneDB $db, string $name, string $ctx): void
    {
        $entries = [];
        for ($i = mt_rand(1, 3); $i > 0; $i--) {
            $kind = mt_rand(0, 2);
            if ($kind === 0) {
                $entries[] = ['insert', mt_rand(0, 1) ? $this->randRecord() : [$this->randRecord(), $this->randRecord()]];
            } elseif ($kind === 1) {
                $upsert = mt_rand(0, 3) === 0;
                $entries[] = $upsert ? ['update', $this->randFilter(), $this->randOps(true), ['upsert' => true]] : ['update', $this->randFilter(), $this->randOps(false)];
            } else {
                $entries[] = ['delete', $this->randFilter()];
            }
        }
        $model = $this->model;
        $next = $this->nextKey;
        $results = [];
        $refused = null;
        $keysUsed = 0;
        foreach ($entries as $i => $entry) {
            if ($entry[0] === 'insert') {
                $records = isset($entry[1][0]) ? $entry[1] : [$entry[1]];
                $results[] = ['n' => count($records), 'keys' => range($next, $next + count($records) - 1)];
                foreach ($records as $record) {
                    $model[$next++] = $record;
                }
                $keysUsed += count($records);
            } elseif ($entry[0] === 'update') {
                $expected = $this->update($model, $entry[1], $entry[2], isset($entry[3]), $after, $inserted);
                if (isset($expected['error'])) {
                    $refused = [$i, $expected['error']];
                    break;
                }
                if ($inserted !== null) {
                    $after[$next] = $inserted;
                    $expected['upserted'] = $next++;
                    $keysUsed++;
                }
                $model = $after;
                $results[] = $expected;
            } else {
                $saved = $this->model;
                $this->model = $model;
                $gone = $this->select($entry[1]);
                $this->model = $saved;
                foreach (array_keys($gone) as $k) {
                    unset($model[$k]);
                }
                $results[] = ['n' => count($gone)];
            }
        }
        $r = $db->bulkWrite($name, $entries);
        $label = "$ctx bulkWrite " . json_encode($entries);
        if ($refused !== null) {
            $this->assertSame(['results', 'error', 'op'], array_keys($r), "$label\n" . json_encode($r));
            $this->assertSame([], $r['results'], $label);
            $this->assertSame($refused[0], $r['op'], $label);
            $this->assertContains($r['error'], $refused[1], $label);
            $this->refusedKeys($keysUsed);
            return;
        }
        $this->assertSame(['results'], array_keys($r), "$label\n" . json_encode($r));
        // The model gave the bulk's records the keys from $base on; the first key the bulk got may lie later, within
        // the slack of refused writes: every key of the bulk moves by that much
        $base = $this->nextKey;
        $shift = 0;
        foreach ($r['results'] as $result) {
            $first = $result['keys'][0] ?? $result['upserted'] ?? null;
            if ($first !== null) {
                $this->takeKey($first, $label);
                $shift = $first - $base;
                break;
            }
        }
        if ($shift > 0) {
            foreach ($results as $i => $result) {
                if (isset($result['keys'])) {
                    $results[$i]['keys'] = array_map(fn ($k) => $k + $shift, $result['keys']);
                }
                if (isset($result['upserted'])) {
                    $results[$i]['upserted'] += $shift;
                }
            }
            $moved = [];
            foreach ($model as $k => $record) {
                $moved[$k >= $base ? $k + $shift : $k] = $record;
            }
            $model = $moved;
            $next += $shift;
        }
        $this->assertSame($results, $r['results'], $label);
        $this->model = $model;
        $this->nextKey = $next;
    }

    /** findOneAndUpdate() / findOneAndDelete(): the first record by the sort (ties in key order) */
    private function findOne(\noneDB $db, string $name, string $ctx): void
    {
        $filter = $this->randFilter();
        $sort = self::pick([null, ['a', 'asc'], ['a', 'desc'], ['n.x', 'asc'], ['n.x', 'desc']]);
        $matches = $this->select($filter);
        $keys = array_keys($matches);
        if ($sort !== null) {
            usort($keys, function ($x, $y) use ($matches, $sort) {
                $c = self::sortCompare(self::resolve($matches[$x], $sort[0]), self::resolve($matches[$y], $sort[0]));
                return ($sort[1] === 'desc' ? -$c : $c) ?: $x <=> $y;
            });
        }
        $target = $keys[0] ?? null;
        $query = $db->query($name);
        if ($filter !== []) {
            $query->where($filter);
        }
        if ($sort !== null) {
            $query->sort($sort[0], $sort[1]);
        }
        $label = "$ctx findOne " . json_encode([$filter, $sort]);
        if (mt_rand(0, 2) === 0) {
            $record = $query->findOneAndDelete();
            $this->assertSame($target === null ? null : self::withKey($matches[$target], $target), $record, $label);
            if ($target !== null) {
                unset($this->model[$target]);
            }
            return;
        }
        $upsert = mt_rand(0, 3) === 0 && !self::namesKey($filter);
        $return = self::pick(['before', 'after']);
        $ops = $this->randOps($upsert);
        $label .= ' ' . json_encode([$ops, $upsert, $return]);
        try {
            if ($target !== null) {
                $new = self::apply($matches[$target], $ops, "record $target");
                $expected = $return === 'before' ? self::withKey($matches[$target], $target) : self::withKey($new, $target);
            } elseif ($upsert) {
                $new = self::upsertRecord($filter, $ops);
            }
            $refusal = null;
        } catch (\DomainException $e) {
            $refusal = $e->getMessage();
        }
        try {
            $record = $query->findOneAndUpdate($ops, ['return' => $return, 'upsert' => $upsert]);
        } catch (\RuntimeException $e) {
            $this->assertNotNull($refusal, "$label: refused: " . $e->getMessage());
            $this->assertSame(\noneDB::WRITE_REJECTED, $e->getCode(), $label);
            $this->assertSame('noneDB: ' . $refusal, $e->getMessage(), $label);
            return;
        }
        $this->assertNull($refusal, "$label: should be refused: $refusal");
        if ($target !== null) {
            $this->assertSame($expected, $record, $label);
            $this->model[$target] = $new;
        } elseif ($upsert) {
            if ($return === 'before') {
                $this->assertNull($record, $label);
                // The inserted record is the only one from the lowest key it may have on (refused writes leave no records)
                $fresh = $db->find($name, ['key' => ['$gte' => $this->nextKey]]);
                $this->assertCount(1, $fresh, $label);
                $key = $fresh[0]['key'];
                $this->assertSame(self::withKey($new, $key), $fresh[0], $label);
            } else {
                $this->assertSame(['key'], array_slice(array_keys($record), -1), $label);
                $key = $record['key'];
                $this->assertSame(self::withKey($new, $key), $record, $label);
            }
            $this->takeKey($key, $label);
            $this->model[$this->nextKey++] = $new;
        } else {
            $this->assertNull($record, $label);
        }
    }

    // ------------------------------------------------------------------
    // Runs
    // ------------------------------------------------------------------

    /** @test */
    public function single(): void
    {
        $this->fuzz('wo', [], 400, 711);
    }

    /** @test */
    public function shardedWithTheSwitchMidRun(): void
    {
        $this->fuzz('wos', ['shardSize' => 6], 400, 712);
    }

    /** @test */
    public function withFieldIndexesOnPaths(): void
    {
        $this->fuzz('woi', [], 350, 713, ['a', 'n.x', 'b']);
        $this->fuzz('wois', ['shardSize' => 7], 350, 714, ['a', 'n.x']);
    }

    /** @test */
    public function withWriteBuffer(): void
    {
        $this->fuzz('wob', ['bufferEnabled' => true], 350, 715);
    }

    /** @test */
    public function twoInstancesWithSeparateCaches(): void
    {
        $this->fuzz('wot', ['shardSize' => 5], 350, 716, ['a'], true);
    }

    /** @test */
    public function manySeeds(): void
    {
        // Extra seeds for longer runs: NONEDB_FUZZ_SEEDS=1,2,3 (as DifferentialFuzzTest)
        $seeds = range(2000, 2007);
        $extra = getenv('NONEDB_FUZZ_SEEDS');
        if (is_string($extra) && trim($extra) !== '') {
            $seeds = array_map('intval', array_filter(array_map('trim', explode(',', $extra)), 'strlen'));
        }
        foreach ($seeds as $seed) {
            $config = $seed % 3 === 0 ? ['shardSize' => 4 + $seed % 5] : [];
            if ($seed % 5 === 2) {
                $config['cacheMemoryLimit'] = 1;
            }
            $this->fuzz('wom' . $seed, $config, 150, $seed, $seed % 2 === 0 ? ['a', 'n.x'] : []);
        }
    }
}
