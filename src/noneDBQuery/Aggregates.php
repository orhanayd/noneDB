<?php

// noneDBQuery: sum, avg, min, max, aggregate, distinct (count() is in Execution)
// Built into noneDB.php by tools/build.php: edit here, never noneDB.php
trait noneDBQuery_Aggregates
{
    // ==========================================
    // AGGREGATION METHODS
    // ==========================================

    /**
     * The numbers of a field in the results (booleans and non-numeric values are left out)
     */
    private function numericTotal(string $field): \noneDB\Internal\Query\Accumulator
    {
        $total = new \noneDB\Internal\Query\Accumulator();
        $this->eachResult(function (array $record) use ($field, $total) {
            $total->add(\noneDB\Internal\Query\Values::fieldValue($record, $field));
        });
        return $total;
    }

    /**
     * Sum of field values: an int while every number is an int and the sum fits, else a float
     * @param string $field
     * @return int|float
     */
    public function sum(string $field): int|float
    {
        return $this->numericTotal($field)->sum();
    }

    /**
     * Average of field values (0.0 when there is no number)
     * @param string $field
     * @return float
     */
    public function avg(string $field): float
    {
        return $this->numericTotal($field)->avg();
    }

    /**
     * Minimum value of field (same ordering as sort())
     * @param string $field
     * @return mixed|null
     */
    public function min(string $field)
    {
        $min = null;
        $found = false;
        $this->eachResult(function (array $record) use ($field, &$min, &$found) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $field);
            if ($value !== null && (!$found || \noneDB\Internal\Query\Values::compareSortValues($value, $min) < 0)) {
                $min = $value;
                $found = true;
            }
        });
        return $min;
    }

    /**
     * Maximum value of field (same ordering as sort())
     * @param string $field
     * @return mixed|null
     */
    public function max(string $field)
    {
        $max = null;
        $found = false;
        $this->eachResult(function (array $record) use ($field, &$max, &$found) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $field);
            if ($value !== null && (!$found || \noneDB\Internal\Query\Values::compareSortValues($value, $max) > 0)) {
                $max = $value;
                $found = true;
            }
        });
        return $max;
    }

    /**
     * Several aggregates in one pass: [name => 'count' | 'sum:field' | 'avg:field' | 'min:field' | 'max:field'] (sum and
     * avg as sum()/avg(); min and max over the numbers, as having() takes them). Without groupBy(): one row over the
     * records (offset/limit select the records). With groupBy(g): one row per group, [g => its value] + the aggregates,
     * in order of first appearance; having() filters the groups; sort()/offset()/limit() apply to the rows.
     * @return array[]
     * @throws \InvalidArgumentException for an invalid spec
     */
    public function aggregate(array $spec): array
    {
        if ($spec === []) {
            throw new \InvalidArgumentException('noneDB: aggregate() needs at least one aggregate');
        }
        $of = [];
        foreach ($spec as $name => $aggregate) {
            $parsed = is_string($name) && $name !== '' && is_string($aggregate) ? self::aggregateOf($aggregate) : null;
            if ($parsed === null) {
                throw new \InvalidArgumentException('noneDB: invalid aggregate ' . var_export($name, true) . ' => ' . var_export($aggregate, true)
                    . " (name => 'count', 'sum:field', 'avg:field', 'min:field' or 'max:field')");
            }
            $of[$name] = $parsed;
        }
        if ($this->groupByField === null) {
            $state = array_map([self::class, 'aggregateStart'], $of);
            $this->eachResult(function (array $record) use ($of, &$state) {
                foreach ($of as $name => $o) {
                    $state[$name] = self::aggregateAdd($state[$name], $o, $record);
                }
            });
            return [self::aggregateRow($state, $of)];
        }
        $group = $this->groupByField;
        if (isset($of[$group])) {
            throw new \InvalidArgumentException("noneDB: '{$group}' is the groupBy() field of the rows, not a name for an aggregate");
        }
        $having = [];
        foreach ($this->havingFilters as $i => $condition) {
            $parsed = in_array($condition['operator'], ['>', '<', '>=', '<=', '=', '!='], true) ? self::aggregateOf($condition['aggregate']) : null;
            if ($parsed !== null) {
                $having[$i] = $parsed; // unknown aggregates and operators are ignored, as get() ignores them
            }
        }
        // The records stream once (no grouping, sort or slice of records): the rows are grouped, sorted and sliced
        $saved = [$this->groupByField, $this->sortKeys, $this->offsetCount, $this->limitCount];
        [$this->groupByField, $this->sortKeys, $this->offsetCount, $this->limitCount] = [null, [], 0, null];
        $groups = [];
        try {
            $this->eachResult(function (array $record) use ($group, $of, $having, &$groups) {
                $value = \noneDB\Internal\Query\Values::fieldValue($record, $group);
                $id = \noneDB\Internal\Query\Values::valueKey($value);
                if (!isset($groups[$id])) {
                    $groups[$id] = [$value, array_map([self::class, 'aggregateStart'], $of), array_map([self::class, 'aggregateStart'], $having)];
                }
                foreach ($of as $name => $o) {
                    $groups[$id][1][$name] = self::aggregateAdd($groups[$id][1][$name], $o, $record);
                }
                foreach ($having as $i => $o) {
                    $groups[$id][2][$i] = self::aggregateAdd($groups[$id][2][$i], $o, $record);
                }
            });
        } finally {
            [$this->groupByField, $this->sortKeys, $this->offsetCount, $this->limitCount] = $saved;
        }
        $rows = [];
        foreach ($groups as [$value, $state, $held]) {
            foreach ($having as $i => $o) {
                if (!self::havingHolds(self::aggregateValue($held[$i], $o), $this->havingFilters[$i])) {
                    continue 2;
                }
            }
            $rows[] = [$group => $value] + self::aggregateRow($state, $of);
        }
        $rows = $this->applySort($rows);
        return $this->offsetCount > 0 || $this->limitCount !== null ? array_slice($rows, $this->offsetCount, $this->limitCount) : $rows;
    }

    /**
     * An aggregate of having() and aggregate(): ['count', null] or [sum|avg|min|max, field]; null when it isn't one
     */
    private static function aggregateOf(string $aggregate): ?array
    {
        if ($aggregate === 'count') {
            return ['count', null];
        }
        return preg_match('/\A(sum|avg|min|max):(.+)\z/s', $aggregate, $m) === 1 ? [$m[1], $m[2]] : null;
    }

    /**
     * The state of an aggregate before any record: a count, an Accumulator (sum, avg), the best number so far (min, max)
     */
    private static function aggregateStart(array $of)
    {
        if ($of[0] === 'count') {
            return 0;
        }
        return $of[0] === 'sum' || $of[0] === 'avg' ? new \noneDB\Internal\Query\Accumulator() : null;
    }

    /**
     * The state after one more record
     */
    private static function aggregateAdd($state, array $of, array $record)
    {
        if ($of[0] === 'count') {
            return $state + 1;
        }
        $value = \noneDB\Internal\Query\Values::fieldValue($record, $of[1]);
        if ($state instanceof \noneDB\Internal\Query\Accumulator) {
            $state->add($value);
            return $state;
        }
        $number = \noneDB\Internal\Query\Accumulator::number($value);
        return $number !== null && ($state === null || ($of[0] === 'min' ? $number < $state : $number > $state)) ? $number : $state;
    }

    /**
     * The value of an aggregate: the count, sum(), avg(), or the smallest/largest number (null when there is none)
     * @return int|float|null
     */
    private static function aggregateValue($state, array $of)
    {
        if ($of[0] === 'sum') {
            return $state->sum();
        }
        return $of[0] === 'avg' ? $state->avg() : $state;
    }

    private static function aggregateRow(array $state, array $of): array
    {
        $row = [];
        foreach ($of as $name => $o) {
            $row[$name] = self::aggregateValue($state[$name], $o);
        }
        return $row;
    }

    /**
     * Whether a group's aggregate passes a having() condition (an aggregate of none never does)
     */
    private static function havingHolds($value, array $having): bool
    {
        if ($value === null) {
            return false;
        }
        switch ($having['operator']) {
            case '>': return $value > $having['value'];
            case '<': return $value < $having['value'];
            case '>=': return $value >= $having['value'];
            case '<=': return $value <= $having['value'];
            case '=': return $value == $having['value'];
            default: return $value != $having['value']; // '!=' (the others are never passed in)
        }
    }

    /**
     * Get unique values of field
     * @param string $field
     * @return array
     */
    public function distinct(string $field): array
    {
        $seen = [];
        $values = [];
        $this->eachResult(function (array $record) use ($field, &$seen, &$values) {
            \noneDB\Internal\Query\Values::collectUnique([$record], $field, $seen, $values);
        });
        return $values;
    }

}
