<?php

// Filters of the facade and the query builder: compilation and matching (values only, no files)

namespace noneDB\Internal\Query;

use function array_flip, array_is_list, array_key_exists, array_keys, array_values, count, implode, in_array, is_array,
is_bool, is_finite, is_float, is_int, is_scalar, is_string, preg_match, preg_replace, stripos, strpos, var_export;

/**
 * @internal
 */
final class Matcher
{
    public const OPERATORS = ['$gt', '$gte', '$lt', '$lte', '$ne', '$eq', '$in', '$nin', '$exists', '$like', '$regex', '$contains',
        '$all', '$size', '$elemMatch', '$type', '$mod', '$not'];

    /**
     * True for a filter value that is an operator spec: a non-empty array whose keys all start with "$"
     * @throws \InvalidArgumentException when operators and plain keys are mixed
     */
    public static function isOperatorSpec($value): bool
    {
        if (!is_array($value) || empty($value)) {
            return false;
        }
        $operators = 0;
        foreach (array_keys($value) as $key) {
            if (is_string($key) && $key !== '' && $key[0] === '$') {
                $operators++;
            }
        }
        if ($operators > 0 && $operators !== count($value)) {
            throw new \InvalidArgumentException('noneDB: a filter value cannot mix operators ($gt, $in, ...) with plain keys');
        }
        return $operators > 0;
    }

    /** Reserved top-level names of a filter: the logical operators and their condition kinds */
    private const LOGICAL = ['$or' => '#or', '$and' => '#and', '$nor' => '#nor'];

    /**
     * Compile filters once per query run (where()/orWhere() groups): operators are validated and patterns
     * turned into regexes here instead of for every record.
     * @return array[] per filter its conditions (compileFilter())
     * @throws \InvalidArgumentException for unknown operators or invalid operands
     */
    public static function compileGroups(array $groups): array
    {
        $compiled = [];
        foreach ($groups as $group) {
            $compiled[] = self::compileFilter($group);
        }
        return $compiled;
    }

    /**
     * Compile one filter: its entries are AND-ed. field => plain value (===) or operator spec; "key" => a key or
     * a list of keys; "$or"/"$and"/"$nor" => a non-empty list of filters.
     * @return array list of [field, null (plain value) | '#keys' | '#or' | '#and' | '#nor' | operator, operand]
     * @throws \InvalidArgumentException for unknown operators or invalid operands
     */
    public static function compileFilter(array $filter): array
    {
        $conditions = [];
        foreach ($filter as $field => $value) {
            $field = (string)$field;
            if (isset(self::LOGICAL[$field])) {
                $conditions[] = ['', self::LOGICAL[$field], self::compileFilterList($field, $value)];
            } elseif (self::isOperatorSpec($value)) {
                foreach ($value as $operator => $operand) {
                    $conditions[] = [$field, $operator, self::compileOperand($operator, $operand)];
                }
            } elseif ($field === 'key') {
                // As find(): key 5, "5" or a list of them
                $conditions[] = ['key', '#keys', array_flip(FindFilter::normalizeKeyFilter($value))];
            } elseif (Values::pathSegments($field) !== null) {
                $conditions[] = [$field, '#path', $value]; // equality of a value read as a path
            } else {
                $conditions[] = [$field, null, $value];
            }
        }
        return $conditions;
    }

    /**
     * Throw what compileFilter() throws, without compiling what can't be wrong (a plain value): the check of a filter
     * before a write takes its lock
     * @throws \InvalidArgumentException for an invalid operator, operand or $or/$and/$nor list
     */
    public static function checkFilter(array $filter): void
    {
        foreach ($filter as $field => $value) {
            if (isset(self::LOGICAL[$field]) || (is_array($value) && self::isOperatorSpec($value))) {
                self::compileFilter([$field => $value]);
            }
        }
    }

    /**
     * The sub-filters of $or/$and/$nor, compiled
     */
    private static function compileFilterList(string $operator, $filters): array
    {
        if (!is_array($filters) || $filters === [] || !array_is_list($filters)) {
            throw new \InvalidArgumentException("noneDB: {$operator} needs a non-empty list of filters");
        }
        $compiled = [];
        foreach ($filters as $filter) {
            if (!is_array($filter)) {
                throw new \InvalidArgumentException("noneDB: {$operator} needs a non-empty list of filters");
            }
            $compiled[] = self::compileFilter($filter);
        }
        return $compiled;
    }

    /**
     * A filter of find(), count(), update(), delete(), ... compiled once per call: [field => value of the entries
     * an === on a top-level field answers (names without "."), the other conditions]. A record matches when every field is present
     * and identical and the conditions match (matchesGroup()).
     */
    public static function compileFacade(array $filter): array
    {
        // The common filter: top-level fields compared with === (no array value, no path, no key, no $or/$and/$nor).
        // It is its own compiled form
        foreach ($filter as $field => $value) {
            if (is_array($value) || $field === 'key' || isset(self::LOGICAL[$field]) || strpos((string)$field, '.') !== false) {
                $plain = [];
                $conditions = [];
                foreach (self::compileFilter($filter) as $condition) {
                    if ($condition[1] === null) {
                        $plain[$condition[0]] = $condition[2];
                    } else {
                        $conditions[] = $condition;
                    }
                }
                return [$plain, $conditions];
            }
        }
        return [$filter, []];
    }

    /**
     * Whether a record matches a filter compiled by compileFacade()
     */
    public static function matches(array $record, array $compiled): bool
    {
        foreach ($compiled[0] as $field => $value) {
            if (!array_key_exists($field, $record) || $record[$field] !== $value) {
                return false;
            }
        }
        return $compiled[1] === [] || self::matchesGroup($record, $compiled[1]);
    }

    private static function compileOperand(string $operator, $operand)
    {
        switch ($operator) {
            case '$in':
            case '$nin':
                if (!is_array($operand)) {
                    throw new \InvalidArgumentException("noneDB: {$operator} needs an array");
                }
                return self::membership($operand);
            case '$like':
                return self::likeSpec($operand);
            case '$regex':
                return self::regexOperand($operand);
            case '$gt':
            case '$gte':
            case '$lt':
            case '$lte':
            case '$ne':
            case '$eq':
            case '$exists':
            case '$contains':
                return $operand;
            case '$all':
                if (!is_array($operand)) {
                    throw new \InvalidArgumentException('noneDB: $all needs an array');
                }
                return array_values($operand);
            case '$size':
                if (!is_int($operand) || $operand < 0) {
                    throw new \InvalidArgumentException('noneDB: $size needs a whole number of at least 0');
                }
                return $operand;
            case '$elemMatch':
                if (!is_array($operand) || $operand === []) {
                    throw new \InvalidArgumentException('noneDB: $elemMatch needs a filter or operators');
                }
                // Operators apply to the element itself; a filter to an element that is an array
                return self::isOperatorSpec($operand) ? ['ops', self::compileSpec($operand)] : ['filter', self::compileFilter($operand)];
            case '$type':
                $types = is_array($operand) ? $operand : [$operand];
                if ($types === [] || !array_is_list($types)) {
                    throw new \InvalidArgumentException('noneDB: $type needs a type name or a list of them');
                }
                foreach ($types as $type) {
                    if (!in_array($type, Values::TYPES, true)) {
                        throw new \InvalidArgumentException('noneDB: unknown $type ' . var_export($type, true) . ' (the types are: ' . implode(', ', Values::TYPES) . ')');
                    }
                }
                return $types;
            case '$mod':
                if (!is_array($operand) || !array_is_list($operand) || count($operand) !== 2 || !is_int($operand[0]) || !is_int($operand[1]) || $operand[0] === 0) {
                    throw new \InvalidArgumentException('noneDB: $mod needs [divisor, remainder]: two whole numbers, the divisor not 0');
                }
                return $operand;
            case '$not':
                if (!self::isOperatorSpec($operand)) {
                    throw new \InvalidArgumentException('noneDB: $not needs operators (such as [\'$gt\' => 5])');
                }
                return self::compileSpec($operand);
            default:
                throw new \InvalidArgumentException("noneDB: unknown operator '{$operator}' (supported: " . implode(', ', self::OPERATORS) . ')');
        }
    }

    /**
     * The operators of a spec, compiled: [[operator, operand], ...]
     */
    private static function compileSpec(array $spec): array
    {
        $compiled = [];
        foreach ($spec as $operator => $operand) {
            $compiled[] = [$operator, self::compileOperand($operator, $operand)];
        }
        return $compiled;
    }

    /**
     * Whether every operator of a compiled spec holds for the field (a missing field: as each operator says)
     */
    private static function matchesSpec(array $record, string $field, array $spec): bool
    {
        foreach ($spec as [$operator, $operand]) {
            if (!self::matchesOperator($record, $field, $operator, $operand)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Check if a record matches one compiled filter (AND of its conditions): plain values compare with ===,
     * $or/$and/$nor apply to their sub-filters, operator conditions apply the operator.
     */
    public static function matchesGroup(array $record, array $conditions): bool
    {
        foreach ($conditions as [$field, $operator, $operand]) {
            if ($operator === null) {
                if (!array_key_exists($field, $record) || $record[$field] !== $operand) {
                    return false;
                }
            } elseif ($operator === '#keys') {
                if (!isset($record['key']) || !is_int($record['key']) || !isset($operand[$record['key']])) {
                    return false;
                }
            } elseif ($operator === '#path') {
                if (Values::fieldValue($record, $field, $has) !== $operand || !$has) {
                    return false;
                }
            } elseif ($operator === '#or') {
                foreach ($operand as $filter) {
                    if (self::matchesGroup($record, $filter)) {
                        continue 2;
                    }
                }
                return false;
            } elseif ($operator === '#and') {
                foreach ($operand as $filter) {
                    if (!self::matchesGroup($record, $filter)) {
                        return false;
                    }
                }
            } elseif ($operator === '#nor') {
                foreach ($operand as $filter) {
                    if (self::matchesGroup($record, $filter)) {
                        return false;
                    }
                }
            } elseif (!self::matchesOperator($record, $field, $operator, $operand)) {
                return false;
            }
        }
        return true;
    }

    /**
     * where() groups AND-ed, OR any orWhere() group. Without where(), only orWhere() groups decide.
     * @param array[] $where compiled where() groups
     * @param array[] $orWhere compiled orWhere() groups
     */
    public static function matchesWhereLogic(array $record, array $where, array $orWhere): bool
    {
        if (!empty($where)) {
            $all = true;
            foreach ($where as $conditions) {
                if (!self::matchesGroup($record, $conditions)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return true;
            }
        }
        foreach ($orWhere as $conditions) {
            if (self::matchesGroup($record, $conditions)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Compiled like()/$like pattern ("^" start anchor, trailing "$" end anchor, rest literal)
     */
    public static function likeSpec($pattern): array
    {
        if (!is_scalar($pattern)) {
            throw new \InvalidArgumentException('noneDB: like pattern must be a string');
        }
        return Values::compileLike((string)$pattern);
    }

    /**
     * Regex for a $regex operand: the pattern body, case-insensitive (delimiter added here)
     */
    private static function regexOperand($pattern): string
    {
        if (!is_string($pattern) || $pattern === '') {
            throw new \InvalidArgumentException('noneDB: $regex needs a non-empty string pattern');
        }
        // Escape the delimiter, but not where "~" is already escaped: skip every "\x" pair first (a "\\"
        // before "~" is an escaped backslash, the "~" still needs escaping)
        $body = preg_replace('/\\\\.(*SKIP)(*FAIL)|~/s', '\\~', $pattern);
        $regex = '~' . $body . '~i' . (preg_match('//u', $pattern) === 1 ? 'u' : '');
        if (@preg_match($regex, '') === false) {
            throw new \InvalidArgumentException("noneDB: invalid \$regex pattern '{$pattern}'");
        }
        return $regex;
    }

    /**
     * Apply a single comparison operator (operand compiled by compileOperand(): $like/$regex are regexes)
     */
    private static function matchesOperator(array $record, string $field, string $operator, $operand): bool
    {
        if (array_key_exists($field, $record)) {
            $hasField = true;
            $fieldValue = $record[$field];
        } else {
            $fieldValue = Values::fieldValue($record, $field, $hasField); // a name with "." as a path
        }

        switch ($operator) {
            case '$gt':
                $c = $hasField ? Values::compareValues($fieldValue, $operand) : null;
                return $c !== null && $c > 0;
            case '$gte':
                $c = $hasField ? Values::compareValues($fieldValue, $operand) : null;
                return $c !== null && $c >= 0;
            case '$lt':
                $c = $hasField ? Values::compareValues($fieldValue, $operand) : null;
                return $c !== null && $c < 0;
            case '$lte':
                $c = $hasField ? Values::compareValues($fieldValue, $operand) : null;
                return $c !== null && $c <= 0;
            case '$ne':
                return !$hasField || $fieldValue !== $operand;
            case '$eq':
                return $hasField && $fieldValue === $operand;
            case '$in':
                return $hasField && self::isMember($fieldValue, $operand);
            case '$nin':
                return !$hasField || !self::isMember($fieldValue, $operand);
            case '$exists':
                return $operand ? $hasField : !$hasField;
            case '$like':
                if (!$hasField || !is_scalar($fieldValue) || is_bool($fieldValue)) {
                    return false;
                }
                return Values::likeMatch($operand, (string)$fieldValue);
            case '$regex':
                if (!$hasField || !is_scalar($fieldValue) || is_bool($fieldValue)) {
                    return false;
                }
                return Values::regexMatch($operand, (string)$fieldValue);
            case '$contains':
                if (!$hasField) {
                    return false;
                }
                if (is_array($fieldValue)) {
                    return in_array($operand, $fieldValue, true);
                }
                if (is_string($fieldValue) && is_scalar($operand) && !is_bool($operand)) {
                    return (string)$operand === '' || strpos($fieldValue, (string)$operand) !== false;
                }
                return false;
            case '$all':
                if (!is_array($fieldValue) || $operand === []) {
                    return false; // an empty $all matches nothing
                }
                foreach ($operand as $item) {
                    if (!in_array($item, $fieldValue, true)) {
                        return false;
                    }
                }
                return true;
            case '$size':
                return is_array($fieldValue) && count($fieldValue) === $operand;
            case '$elemMatch':
                if (!is_array($fieldValue)) {
                    return false;
                }
                foreach ($fieldValue as $element) {
                    if ($operand[0] === 'ops' ? self::matchesSpec(['#' => $element], '#', $operand[1])
                        : is_array($element) && self::matchesGroup($element, $operand[1])) {
                        return true;
                    }
                }
                return false;
            case '$type':
                return $hasField && Values::hasType($fieldValue, $operand);
            case '$mod':
                // An int, or a finite float in the int range taken toward zero; PHP's sign rule; -1 divides everything
                if (is_float($fieldValue) && is_finite($fieldValue) && $fieldValue >= -9.2233720368547758E18 && $fieldValue < 9.2233720368547758E18) {
                    $fieldValue = (int)$fieldValue;
                }
                return is_int($fieldValue) && ($operand[0] === -1 ? 0 : $fieldValue % $operand[0]) === $operand[1];
            case '$not':
                return !self::matchesSpec($record, $field, $operand);
            default:
                throw new \InvalidArgumentException("noneDB: unknown operator '{$operator}' (supported: " . implode(', ', self::OPERATORS) . ')');
        }
    }

    /**
     * Value list for strict membership tests: longer lists become a hash set of exact identities
     * (Values::valueKey: same result as in_array(..., true), without scanning the list per record)
     * @return array|\stdClass
     */
    public static function membership(array $values)
    {
        if (count($values) <= 8) {
            return $values;
        }
        $set = [];
        foreach ($values as $value) {
            $set[Values::valueKey($value)] = true;
        }
        return (object)['set' => $set];
    }

    public static function isMember($value, $membership): bool
    {
        if ($membership instanceof \stdClass) {
            return isset($membership->set[Values::valueKey($value)]);
        }
        return in_array($value, $membership, true);
    }

    /**
     * Case-insensitive substring test with Unicode case folding when mbstring is available
     */
    public static function containsIgnoreCase(string $haystack, string $needle): bool
    {
        if (Values::hasMbstring() && preg_match('//u', $haystack) === 1 && preg_match('//u', $needle) === 1) {
            return strpos(Values::foldCase($haystack), Values::foldCase($needle)) !== false;
        }
        return stripos($haystack, $needle) !== false;
    }
}
