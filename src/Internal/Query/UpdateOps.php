<?php

// Update operators: checking a spec and applying it to a record (values only, no files)

namespace noneDB\Internal\Query;

use noneDB\Internal\Core\WriteRejected;

use const NAN, PHP_INT_MIN;

use function array_flip, array_is_list, array_key_exists, array_key_last, array_keys, array_merge, array_pop, array_shift, array_slice, count,
implode, in_array, is_array, is_finite, is_float, is_int, is_string, preg_match, strlen, strncmp, strpos;

/**
 * The operators of update(), modify(), upsert(), findOneAndUpdate() and bulkWrite() (docs/API.md "update
 * operators"). A spec maps each operator to its fields: set => [path => value], unset => [path, ...], ...
 * Fields are paths (Values::fieldValue()); "key" is never one.
 * @internal
 */
final class UpdateOps
{
    /** The operators, in the order they apply to a record (setOnInsert: only to the record an upsert inserts) */
    public const OPERATORS = ['set', 'unset', 'rename', 'inc', 'mul', 'min', 'max', 'push', 'addToSet', 'pull', 'pop', 'setOnInsert'];

    /**
     * Why a spec can't be applied (the "error" of the call), or null. Checked before anything is read.
     * $set is given the fields of a spec that is one "set" of top-level names (plainSet()), else null
     */
    public static function check($ops, bool $upsert, &$set = null): ?string
    {
        $set = null;
        if (!is_array($ops) || $ops === []) {
            return 'Please check your update parameters';
        }
        // The common call, one "set" of top-level fields: distinct keys of one array can't conflict
        $set = self::plainSet($ops);
        if ($set !== null) {
            return null;
        }
        $paths = [];
        foreach ($ops as $op => $fields) {
            if (!in_array($op, self::OPERATORS, true)) {
                return "unknown update operator '{$op}'";
            }
            if (!is_array($fields)) {
                return 'Please check your update parameters';
            }
            if ($op === 'setOnInsert' && !$upsert) {
                return 'setOnInsert needs upsert';
            }
            if ($op === 'unset') {
                if (!array_is_list($fields)) {
                    return 'Please check your update parameters';
                }
                foreach ($fields as $path) {
                    if (!is_string($path) && !is_int($path)) {
                        return 'Please check your update parameters';
                    }
                    $paths[] = (string)$path;
                }
                continue;
            }
            foreach ($fields as $path => $value) {
                $path = (string)$path;
                $paths[] = $path;
                switch ($op) {
                    case 'rename':
                        if (!is_string($value) && !is_int($value)) {
                            return 'Please check your update parameters';
                        }
                        $paths[] = (string)$value;
                        break;
                    case 'inc':
                    case 'mul':
                        if (!is_int($value) && !(is_float($value) && is_finite($value))) {
                            return "{$op} needs a finite number for '{$path}'";
                        }
                        break;
                    case 'pop':
                        if ($value !== 1 && $value !== -1) {
                            return "pop needs 1 or -1 for '{$path}'";
                        }
                        break;
                    case 'push':
                    case 'addToSet':
                    case 'pull':
                        if (self::listOperand($op, $value) === null) {
                            return "invalid {$op} value for '{$path}'";
                        }
                        break;
                }
            }
        }
        foreach ($paths as $i => $path) {
            if ($path === 'key' || strncmp($path, 'key.', 4) === 0) {
                return 'Please check your update parameters';
            }
            for ($j = $i + 1, $n = count($paths); $j < $n; $j++) {
                if (self::overlaps($path, $paths[$j])) {
                    return "update paths conflict: '{$path}' and '{$paths[$j]}'";
                }
            }
        }
        return null;
    }

    /**
     * Two paths name the same value, or one lies inside the other ("a" and "a.b")
     */
    private static function overlaps(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (strlen($a) > strlen($b)) {
            [$a, $b] = [$b, $a];
        }
        return strncmp($b, $a . '.', strlen($a) + 1) === 0;
    }

    /**
     * The operand of push/addToSet/pull as [values, slice]: a value or ['$each' => list] (push: + '$slice' => int;
     * pull: ['$in' => list] instead); null when invalid
     */
    private static function listOperand(string $op, $value): ?array
    {
        $dollar = false;
        if (is_array($value)) {
            foreach (array_keys($value) as $k) {
                if (is_string($k) && $k !== '' && $k[0] === '$') {
                    $dollar = true;
                    break;
                }
            }
        }
        if (!$dollar) {
            return [[$value], null];
        }
        $allowed = $op === 'pull' ? ['$in'] : ($op === 'push' ? ['$each', '$slice'] : ['$each']);
        foreach (array_keys($value) as $k) {
            if (!in_array($k, $allowed, true)) {
                return null;
            }
        }
        $list = $value[$op === 'pull' ? '$in' : '$each'] ?? null;
        if (!is_array($list) || !array_is_list($list)) {
            return null;
        }
        $slice = $value['$slice'] ?? null;
        if ($slice !== null && !is_int($slice)) {
            return null;
        }
        return [$list, $slice];
    }

    /**
     * The amount of decrement(): the negated number; NAN (refused by check()) for PHP_INT_MIN, which has no int
     * negation; anything else as it is (check() refuses it)
     */
    public static function negated($amount)
    {
        if (is_int($amount)) {
            return $amount === PHP_INT_MIN ? NAN : -$amount;
        }
        return is_float($amount) ? -$amount : $amount;
    }

    /**
     * The fields of a spec that is one "set" of top-level names other than "key" (the common call), or null: such a
     * spec needs no walk through the operators, and a record takes it as array_replace() does
     */
    public static function plainSet(array $ops): ?array
    {
        if (count($ops) !== 1 || !isset($ops['set']) || !is_array($ops['set'])) {
            return null;
        }
        foreach ($ops['set'] as $path => $value) {
            if ($path === 'key' || strpos((string)$path, '.') !== false) {
                return null;
            }
        }
        return $ops['set'];
    }

    /**
     * A record with the spec applied (setOnInsert left out); its "key", if any, stays its last member (as a record
     * read back). $label names the record in messages ("record 5").
     * @throws WriteRejected when an operator doesn't apply to the record's value
     */
    public static function apply(array $record, array $ops, string $label): array
    {
        // One operator (the common call): no need to walk the order of all of them
        foreach (count($ops) === 1 ? $ops : array_flip(self::OPERATORS) as $op => $unused) {
            if (!isset($ops[$op]) || $op === 'setOnInsert') {
                continue;
            }
            if ($op === 'set') {
                foreach ($ops['set'] as $path => $operand) {
                    if (array_key_exists($path, $record) || strpos((string)$path, '.') === false) {
                        $record[$path] = $operand; // a top-level field (what write() does for it)
                    } else {
                        $record = self::write($record, (string)$path, $operand, $label);
                    }
                }
                continue;
            }
            if ($op === 'unset') {
                foreach ($ops[$op] as $path) {
                    $record = self::remove($record, (string)$path);
                }
                continue;
            }
            foreach ($ops[$op] as $path => $operand) {
                $path = (string)$path;
                $current = Values::fieldValue($record, $path, $found);
                switch ($op) {
                    case 'rename':
                        if ($found) {
                            $record = self::write(self::remove($record, $path), (string)$operand, $current, $label);
                        }
                        break;
                    case 'inc':
                    case 'mul':
                        $record = self::write($record, $path, self::arithmetic($op, $found, $current, $operand, $path, $label), $label);
                        break;
                    case 'min':
                    case 'max':
                        $c = $found ? Values::compareSortValues($operand, $current) : 0;
                        if (!$found || ($op === 'min' ? $c < 0 : $c > 0)) {
                            $record = self::write($record, $path, $operand, $label);
                        }
                        break;
                    case 'push':
                    case 'addToSet':
                        [$values, $slice] = self::listOperand($op, $operand);
                        $list = $found ? self::listOf($op, $current, $path, $label) : [];
                        if ($op === 'push') {
                            $list = array_merge($list, $values);
                        } else {
                            foreach ($values as $value) {
                                if (!in_array($value, $list, true)) {
                                    $list[] = $value;
                                }
                            }
                        }
                        if ($slice !== null) {
                            $list = $slice >= 0 ? array_slice($list, 0, $slice) : array_slice($list, $slice);
                        }
                        $record = self::write($record, $path, $list, $label);
                        break;
                    case 'pull':
                        if ($found) {
                            [$values] = self::listOperand($op, $operand);
                            $kept = [];
                            foreach (self::listOf($op, $current, $path, $label) as $value) {
                                if (!in_array($value, $values, true)) {
                                    $kept[] = $value;
                                }
                            }
                            $record = self::write($record, $path, $kept, $label);
                        }
                        break;
                    case 'pop':
                        if ($found) {
                            $list = self::listOf($op, $current, $path, $label);
                            if ($list !== []) {
                                $operand === 1 ? array_pop($list) : array_shift($list);
                                $record = self::write($record, $path, $list, $label);
                            }
                        }
                        break;
                }
            }
        }
        if (array_key_exists('key', $record) && array_key_last($record) !== 'key') {
            $key = $record['key'];
            unset($record['key']);
            $record['key'] = $key;
        }
        return $record;
    }

    /**
     * The new value of inc/mul
     * @throws WriteRejected
     */
    private static function arithmetic(string $op, bool $found, $current, $amount, string $path, string $label)
    {
        if (!$found) {
            return $op === 'inc' ? $amount : (is_int($amount) ? 0 : 0.0);
        }
        if (!is_int($current) && !is_float($current)) {
            throw new WriteRejected("{$op}: '{$path}' of {$label} is not a number");
        }
        $result = $op === 'inc' ? $current + $amount : $current * $amount;
        if (is_int($current) && is_int($amount) && !is_int($result)) {
            throw new WriteRejected("{$op}: '{$path}' of {$label} overflows");
        }
        if (is_float($result) && !is_finite($result)) {
            throw new WriteRejected("{$op}: '{$path}' of {$label} is not finite");
        }
        return $result;
    }

    /**
     * The value of a list operator's field: a list ([] included)
     * @throws WriteRejected
     */
    private static function listOf(string $op, $value, string $path, string $label): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new WriteRejected("{$op}: '{$path}' of {$label} is not a list");
        }
        return $value;
    }

    /**
     * A record with a value written at a field: the top-level key when the record has it or the name isn't a path;
     * else along the path, missing levels created as objects; a list takes only an index up to its length
     * @throws WriteRejected when a level on the way is not an array, or a list without that index
     */
    public static function write(array $record, string $path, $value, string $label): array
    {
        $segments = array_key_exists($path, $record) ? null : Values::pathSegments($path);
        if ($segments === null) {
            $record[$path] = $value;
            return $record;
        }
        return self::writeAt($record, $segments, 0, $value, $path, $label);
    }

    private static function writeAt(array $node, array $segments, int $i, $value, string $path, string $label): array
    {
        $segment = $segments[$i];
        if ($node !== [] && array_is_list($node)) {
            if (preg_match('/\A(0|[1-9][0-9]*)\z/', $segment) !== 1 || (int)$segment > count($node)) {
                throw new WriteRejected("cannot set '{$path}' of {$label}: '" . implode('.', array_slice($segments, 0, $i)) . "' is a list");
            }
            $segment = (int)$segment;
        }
        if ($i === count($segments) - 1) {
            $node[$segment] = $value;
            return $node;
        }
        $child = array_key_exists($segment, $node) ? $node[$segment] : [];
        if (!is_array($child)) {
            throw new WriteRejected("cannot set '{$path}' of {$label}: '" . implode('.', array_slice($segments, 0, $i + 1)) . "' is not an object");
        }
        $node[$segment] = self::writeAt($child, $segments, $i + 1, $value, $path, $label);
        return $node;
    }

    /**
     * A record without a field: the top-level key when the record has it or the name isn't a path; else along the
     * path (an element of a list becomes null, a list never gets a hole); a missing level: unchanged
     */
    public static function remove(array $record, string $path): array
    {
        $segments = array_key_exists($path, $record) ? null : Values::pathSegments($path);
        if ($segments === null) {
            unset($record[$path]);
            return $record;
        }
        return self::removeAt($record, $segments, 0);
    }

    private static function removeAt(array $node, array $segments, int $i): array
    {
        $segment = $segments[$i];
        if (!array_key_exists($segment, $node)) {
            return $node;
        }
        if ($i === count($segments) - 1) {
            if (array_is_list($node)) {
                $node[$segment] = null;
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

    /**
     * The record an upsert inserts when nothing matched: the equality fields of the filters (plain values and $eq,
     * those of $and too; $or and $nor are left out), then setOnInsert, then the other operators
     * @param array[] $filters The filters (the query builder: its where() groups)
     * @throws WriteRejected
     */
    public static function upsertRecord(array $filters, array $ops): array
    {
        $record = [];
        foreach ($filters as $filter) {
            $record = self::equalities($record, $filter);
        }
        foreach ($ops['setOnInsert'] ?? [] as $path => $value) {
            $record = self::write($record, (string)$path, $value, 'the new record');
        }
        $record = self::apply($record, $ops, 'the new record');
        if ($record === []) {
            throw new WriteRejected('upsert would insert an empty record');
        }
        return $record;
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
            } elseif (Matcher::isOperatorSpec($value)) {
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
     * True when a filter names "key" (at its top level or in $and): an upsert can't choose a record's key
     */
    public static function filterNamesKey(array $filter): bool
    {
        foreach ($filter as $field => $value) {
            if ((string)$field === 'key') {
                return true;
            }
            if ((string)$field === '$and' && is_array($value)) {
                foreach ($value as $sub) {
                    if (is_array($sub) && self::filterNamesKey($sub)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}
