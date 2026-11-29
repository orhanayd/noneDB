<?php

// noneDBQuery: update, modify, upsert, increment, findOneAndUpdate, delete, removeFields
// Built into noneDB.php by tools/build.php: edit here, never noneDB.php
trait noneDBQuery_Writes
{
    // ==========================================
    // WRITE METHODS
    // ==========================================

    /**
     * Set fields of the matching records (sort/offset/limit select which ones): modify(['set' => $set])
     * @param array $set field => value
     * @return array ["n" => matching records] or ["n" => 0, "error" => message]
     */
    public function update(array $set): array
    {
        return $this->modify(['set' => $set]);
    }

    /**
     * Change the matching records with update operators (sort/offset/limit select which ones): set, unset, rename,
     * inc, mul, min, max, push, addToSet, pull, pop (docs/QUERY.md). Selection and write are one atomic step.
     * @return array ["n" => matching records] or ["n" => 0, "error" => message] (nothing changed)
     */
    public function modify(array $ops): array
    {
        return $this->writeOps($ops, false);
    }

    /**
     * modify(), or, when nothing matches, insert one record: the equality fields of the where() groups, then
     * setOnInsert, then the operators
     * @return array ["n" => matching records] (+ "upserted" => key of the new record) or ["n" => 0, "error" => message]
     */
    public function upsert(array $ops): array
    {
        return $this->writeOps($ops, true);
    }

    /**
     * Add an amount to a field of the matching records: modify(['inc' => [$field => $by]])
     * @param int|float $by
     */
    public function increment(string $field, $by = 1): array
    {
        return $this->modify(['inc' => [$field => $by]]);
    }

    /**
     * Subtract an amount from a field of the matching records
     * @param int|float $by
     */
    public function decrement(string $field, $by = 1): array
    {
        return $this->modify(['inc' => [$field => \noneDB\Internal\Query\UpdateOps::negated($by)]]);
    }

    private function writeOps(array $ops, bool $upsert): array
    {
        $txn = $this->kernel()->rt->txn;
        if ($txn !== null && !$txn['in']) {
            // Inside a transaction: an answer with an error is thrown, and a failure ends the transaction
            return $this->kernel()->transaction->write($this->dbname, function () use ($ops, $upsert) {
                return $this->writeOps($ops, $upsert);
            });
        }
        $crud = $this->kernel()->crud;
        $error = $crud->opsError($ops, $upsert) ?? $this->upsertFilterError($upsert);
        if ($error !== null) {
            return ['n' => 0, 'error' => $error];
        }
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $crud->refusable($dbname, function () use ($ops, $upsert, $crud, $dbname) {
            $n = 0;
            $this->eachTargetSegment(function (string $dbname, ?int $segment, array $records) use ($ops, $crud, &$n) {
                $n += count($crud->applyOps($dbname, $segment, $records, $ops));
            });
            if ($n > 0 || !$upsert) {
                return ['n' => $n];
            }
            return ['n' => 0, 'upserted' => $crud->insertOne($dbname, \noneDB\Internal\Query\UpdateOps::upsertRecord($this->whereFilters, $ops))];
        }, 'update');
    }

    /**
     * An upsert can't choose a record's key: a where() group naming "key" is an error
     */
    private function upsertFilterError(bool $upsert): ?string
    {
        if ($upsert) {
            foreach ($this->whereFilters as $group) {
                if (\noneDB\Internal\Query\UpdateOps::filterNamesKey($group)) {
                    return 'upsert filter cannot contain key';
                }
            }
        }
        return null;
    }

    /**
     * Change the first matching record (filters, sort, offset) with update operators; selection and write are one
     * atomic step
     * @param array $options 'return' => 'before' (default) | 'after'; 'upsert' => bool (nothing matched: insert as
     *                       upsert() does; 'after' returns the new record)
     * @return array|null The record before or after the change; null when nothing matched
     * @throws \InvalidArgumentException for invalid operators or options
     * @throws \RuntimeException WRITE_REJECTED when an operator doesn't apply to the record (nothing changed)
     */
    public function findOneAndUpdate(array $ops, array $options = []): ?array
    {
        \noneDB\Internal\Config\Configuration::checkNames($options, ['return', 'upsert'], 'option', ' of findOneAndUpdate()');
        $return = $options['return'] ?? 'before';
        if ($return !== 'before' && $return !== 'after') {
            throw new \InvalidArgumentException("noneDB: 'return' must be 'before' or 'after'");
        }
        $upsert = isset($options['upsert']) && \noneDB\Internal\Config\Configuration::optionBool('upsert', $options['upsert']);
        $crud = $this->kernel()->crud;
        $error = $crud->opsError($ops, $upsert) ?? $this->upsertFilterError($upsert);
        if ($error !== null) {
            throw new \InvalidArgumentException("noneDB: {$error}");
        }
        return $this->writeFirst('findOneAndUpdate', function (string $dbname, ?int $segment, int $key, array $record) use ($ops, $return, $crud) {
            $after = $crud->applyOps($dbname, $segment, [$key => $record], $ops)[$key];
            return $return === 'after' ? $after : $record;
        }, !$upsert ? null : function (string $dbname) use ($ops, $return, $crud) {
            $record = \noneDB\Internal\Query\UpdateOps::upsertRecord($this->whereFilters, $ops);
            $record['key'] = $crud->insertOne($dbname, $record);
            return $return === 'after' ? $record : null;
        });
    }

    /**
     * Delete the first matching record (filters, sort, offset); selection and delete are one atomic step
     * @return array|null The deleted record; null when nothing matched
     */
    public function findOneAndDelete(): ?array
    {
        return $this->writeFirst('findOneAndDelete', function (string $dbname, ?int $segment, int $key, array $record) {
            $this->kernel()->writer->deleteSegmentRecords($dbname, $segment, [$key => $record]);
            return $record;
        });
    }

    /**
     * The first record of the query (filters, sort, offset; limit(0): none) under the exclusive lock:
     * $write($dbname, $segment, $key, $record) or, when none matches, $none($dbname) gives the result
     */
    private function writeFirst(string $op, callable $write, ?callable $none = null): ?array
    {
        $txn = $this->kernel()->rt->txn;
        if ($txn !== null && !$txn['in']) {
            // Its result is a record: a field named "error" is data
            return $this->kernel()->transaction->write($this->dbname, function () use ($op, $write, $none) {
                return $this->writeFirst($op, $write, $none);
            }, false);
        }
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $this->kernel()->crud->refusable($dbname, function () use ($write, $none, $dbname) {
            $limit = $this->limitCount;
            $this->limitCount = $limit === null ? 1 : min(1, $limit);
            $result = null;
            $found = false;
            try {
                $this->eachTargetSegment(function (string $dbname, ?int $segment, array $records) use ($write, &$result, &$found) {
                    foreach ($records as $key => $record) {
                        $result = $write($dbname, $segment, $key, $record);
                        $found = true;
                    }
                });
            } finally {
                $this->limitCount = $limit;
            }
            return $found || $none === null ? $result : $none($dbname);
        }, $op, null);
    }

    /**
     * Delete matching records (sort/offset/limit select which ones)
     * @return array ["n" => count]
     */
    public function delete(): array
    {
        $txn = $this->kernel()->rt->txn;
        if ($txn !== null && !$txn['in']) {
            return $this->kernel()->transaction->write($this->dbname, function () {
                return $this->delete();
            });
        }
        // Under the database's exclusive lock: selecting and writing are one atomic step
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $this->kernel()->locks->withLock($dbname, true, function () {
            $n = 0;
            $this->eachTargetSegment(function (string $dbname, ?int $segment, array $records) use (&$n) {
                $n += $this->kernel()->writer->deleteSegmentRecords($dbname, $segment, $records);
            });
            return ['n' => $n];
        }, 'delete');
    }

    /**
     * Remove fields from the stored matching records (permanent): modify(['unset' => $fields]) that reports what it removed
     * @param array $fields Fields to remove ("key" can't be removed)
     * @return array ["n" => count of changed records, "fields_removed" => the fields some record held]
     */
    public function removeFields(array $fields): array
    {
        $txn = $this->kernel()->rt->txn;
        if ($txn !== null && !$txn['in']) {
            return $this->kernel()->transaction->write($this->dbname, function () use ($fields) {
                return $this->removeFields($fields);
            });
        }
        if (empty($fields)) {
            return ['n' => 0, 'fields_removed' => [], 'error' => 'No fields specified'];
        }
        $fieldsToRemove = array_values(array_filter($fields, function ($f) {
            return $f !== 'key';
        }));
        if (empty($fieldsToRemove)) {
            return ['n' => 0, 'fields_removed' => [], 'error' => 'Cannot remove reserved field: key'];
        }
        $ops = ['unset' => $fieldsToRemove];
        $crud = $this->kernel()->crud;
        $error = $crud->opsError($ops, false);
        if ($error !== null) {
            return ['n' => 0, 'fields_removed' => [], 'error' => $error];
        }
        // A refusal (the schema requires a field) answers as every refused write of the builder does
        $dbname = $this->kernel()->layout->normalizeDbName($this->dbname);
        return $crud->refusable($dbname, function () use ($ops, $crud, $fieldsToRemove) {
            $n = 0;
            $removed = [];
            // Fields are removed from the stored records, never from a projected/joined result
            $this->eachTargetSegment(function (string $dbname, ?int $segment, array $records) use ($ops, $crud, $fieldsToRemove, &$n, &$removed) {
                foreach ($records as $record) {
                    foreach ($fieldsToRemove as $field) {
                        \noneDB\Internal\Query\Values::fieldValue($record, $field, $found);
                        if ($found) {
                            $removed[$field] = true;
                        }
                    }
                }
                foreach ($crud->applyOps($dbname, $segment, $records, $ops) as $key => $after) {
                    if ($after !== $records[$key]) {
                        $n++;
                    }
                }
            });
            return [
                'n' => $n,
                'fields_removed' => array_values(array_filter($fieldsToRemove, function ($f) use ($removed) {
                    return isset($removed[$f]);
                }))
            ];
        }, 'removeFields', ['n' => 0, 'fields_removed' => []]);
    }
}
