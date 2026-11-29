<?php

// sum(), avg(), min(), max()

namespace noneDB\Internal\Query;

/**
 * @internal
 */
final class Aggregation
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;

    private $layout;
    private $locks;
    private $planner;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        unset($this->layout, $this->locks, $this->planner);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
    }

    /**
     * A handle to another service, bound on first use
     */
    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }

    /**
     * Drop the handles to the kernel and the other services (the instance is gone)
     */
    public function unbind(): void
    {
        $this->layout = null;
        $this->locks = null;
        $this->planner = null;
        $this->k = null;
    }

    // ==========================================
    // AGGREGATION METHODS
    // ==========================================

    /**
     * Sum of the numbers of a field (ints exact while the sum fits, else a float)
     * @param string $dbname
     * @param string $field
     * @param mixed $filter
     * @return float|int
     */
    public function sum($dbname, $field, $filter = 0)
    {
        return $this->total($dbname, $field, $filter)->sum();
    }

    /**
     * The numbers of a field in the records matching the filter (Accumulator: ints exact, floats compensated),
     * read under the database's shared lock
     */
    private function total($dbname, $field, $filter)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $filter) {
            $total = new Accumulator();
            $this->planner->eachMatch($dbname, $filter, function (array $records) use ($field, $total) {
                foreach ($records as $record) {
                    $total->add(Values::fieldValue($record, $field));
                }
            }, true);
            return $total;
        });
    }

    /**
     * Mean of the numbers of a field (0.0 when there is none)
     * @param string $dbname
     * @param string $field
     * @param mixed $filter
     * @return float
     */
    public function avg($dbname, $field, $filter = 0)
    {
        return $this->total($dbname, $field, $filter)->avg();
    }

    /**
     * Get minimum value of a field
     * @param string $dbname
     * @param string $field
     * @param mixed $filter
     * @return mixed|null
     */
    public function min($dbname, $field, $filter = 0)
    {
        return $this->extreme($dbname, $field, $filter, -1);
    }

    /**
     * Get maximum value of a field
     * @param string $dbname
     * @param string $field
     * @param mixed $filter
     * @return mixed|null
     */
    public function max($dbname, $field, $filter = 0)
    {
        return $this->extreme($dbname, $field, $filter, 1);
    }

    /**
     * The smallest ($sign -1) or largest ($sign 1) value of a field in the records matching the filter, under the
     * database's shared lock
     */
    private function extreme($dbname, $field, $filter, int $sign)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname, $field, $filter, $sign) {
            // The order of sort() (and of the query builder's min()/max()); loose < depended on the insertion order
            $best = null;
            $this->planner->eachMatch($dbname, $filter, function (array $records) use ($field, $sign, &$best) {
                foreach ($records as $record) {
                    $value = Values::fieldValue($record, $field);
                    // compareSortValues() is <=>: -1, 0 or 1
                    if ($value !== null && ($best === null || Values::compareSortValues($value, $best) === $sign)) {
                        $best = $value;
                    }
                }
            }, true);
            return $best;
        });
    }
}
