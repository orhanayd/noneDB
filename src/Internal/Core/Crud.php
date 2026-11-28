<?php

// find(), insert(), update(), delete()

namespace noneDB\Internal\Core;

use noneDB\Internal\Config\Configuration;
use noneDB\Internal\Query\Matcher;
use noneDB\Internal\Query\UpdateOps;
use noneDB\Internal\Storage\Segments;

use function array_is_list, array_key_exists, array_key_last, array_keys, array_replace, array_values, count, in_array, is_array, is_callable, is_int,
is_string;

use const JSON_PRESERVE_ZERO_FRACTION;

/**
 * @internal
 */
final class Crud
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $autoCreateDB;
    private $bufferEnabled;
    private $txn;
    private $buffer;
    private $findFilter;
    private $io;
    private $layout;
    private $locks;
    private $rules;
    private $scope;
    private $segments;
    private $transaction;
    private $writer;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->findFilter, $this->io, $this->layout, $this->locks, $this->rules, $this->scope, $this->segments, $this->transaction, $this->writer);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
        $k = $this->k;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->bufferEnabled = &$k->bufferEnabled;
        $this->txn = &$this->rt->txn;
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
        $this->buffer = null;
        $this->findFilter = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->rules = null;
        $this->scope = null;
        $this->segments = null;
        $this->transaction = null;
        $this->writer = null;
        $this->k = null;
        $this->rt = null;
    }

    /**
     * The records matching the filters, in key order (a "key" filter: in its order)
     * @param string $dbname
     * @param mixed $filters 0/null/[] for all records, or an array of field => value (strict ===);
     *                       a "key" entry selects by record key (int or list of ints)
     * @return array|false False when the database doesn't exist and autoCreateDB is off, or for invalid filters
     */
    public function find($dbname, $filters = 0)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        if ($filters === null || is_int($filters)) {
            $filters = [];
        }
        if (!is_array($filters)) {
            return false;
        }
        return $this->locks->withReadLock($dbname, function () use ($dbname, $filters) {
            return $this->findUnlocked($dbname, $filters);
        });
    }

    public function findUnlocked($dbname, array $filters)
    {
        if (!$this->segments->dbExists($dbname)) {
            // Reads never create databases
            return $this->autoCreateDB ? [] : false;
        }
        return array_values($this->findFilter->selectRecords($dbname, $filters));
    }

    /**
     * Check if a non-empty array is a list of records: sequential 0..n-1 keys, every element an array
     * @return bool
     */
    private function isRecordList(array $data)
    {
        $i = 0;
        foreach ($data as $k => $v) {
            if ($k !== $i++ || !is_array($v)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Validate insert data
     * @param bool $keep Give the encoding of every record too, as a record is stored (FileIO::encodeRecord()): the
     *                   write buffer takes its lines from it
     * @return array [items, error|null, encodings|null]
     */
    private function validateInsertData($data, bool $keep = false)
    {
        if (!is_array($data)) {
            return [[], "insert data must be array", null];
        }
        if (empty($data)) {
            return [[], "insert data must not be empty", null];
        }
        $keys = array_keys($data);
        $looksLikeList = is_int($keys[0]) && is_array($data[$keys[0]]);
        if (!$looksLikeList) {
            return $this->validItems([$data], $keep); // one record: its encoding takes care of the floats itself
        }
        if (!$this->isRecordList($data)) {
            return [[], "insert data must be either one record or a list of records", null];
        }
        $items = array_values($data);
        return $this->io->withExactFloats(function () use ($items, $keep) {
            return $this->validItems($items, $keep);
        });
    }

    /**
     * @return array [items, error|null, encodings|null] (validateInsertData())
     */
    private function validItems(array $items, bool $keep): array
    {
        $encodings = $keep ? [] : null;
        foreach ($items as $item) {
            if (array_key_exists('key', $item)) {
                return [[], "You cannot set key name to key", null];
            }
            $json = $this->io->encodeJson($item, false, JSON_PRESERVE_ZERO_FRACTION);
            if ($json === false) {
                return [[], "insert data cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value)", null];
            }
            if ($keep) {
                $encodings[] = $json;
            }
        }
        return [$items, null, $encodings];
    }

    /**
     * Insert one record or a list of records: each gets the next key
     * @param string $dbname
     * @param array $data One record, or a list of records
     * @return array ['n' => inserted count, 'keys' => their keys, ascending] (written through the write buffer: ['n'
     *               => inserted count], the keys are given at the flush) or ['n' => 0, 'error' => message]
     */
    public function insert($dbname, $data)
    {
        if ($this->txn !== null && !$this->txn['in']) {
            // Inside a transaction: an answer with an error is thrown, and a failure ends the transaction
            return $this->transaction->write($dbname, function () use ($dbname, $data) {
                return $this->insert($dbname, $data);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        list($items, $error, $encodings) = $this->validateInsertData($data, $this->bufferEnabled && $this->txn === null);
        if ($error !== null) {
            return array("n" => 0, "error" => $error);
        }
        return $this->refusable($dbname, function () use ($dbname, $items, $encodings) {
            // A unique rule needs the records in the data (the buffer holds no index): they are written directly;
            // so are the records of a transaction, which commits them with its other writes
            if ($encodings !== null) {
                $ruled = $this->segments->has($dbname, Segments::RULES);
                if (!$ruled || $this->rules->rulesOf($dbname)['unique'] === []) {
                    if ($ruled) {
                        $this->rules->checkWrite($dbname, [], $items, true);
                    }
                    return $this->buffer->insertBuffered($dbname, $encodings);
                }
            }
            if ($this->locks->bufferFlagged($dbname)) {
                $this->buffer->flushPendingBuffers($dbname);
            }
            return $this->writer->insertRecords($dbname, $items);
        }, 'insert');
    }

    /**
     * Delete the records matching the filters
     * @param string $dbname
     * @param array $data Filters (same rules as find); [] deletes every record
     * @return array ['n' => deleted count]
     */
    public function delete($dbname, $data)
    {
        if ($this->txn !== null && !$this->txn['in']) {
            return $this->transaction->write($dbname, function () use ($dbname, $data) {
                return $this->delete($dbname, $data);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        if (!is_array($data)) {
            return array("n" => 0, "error" => "Please check your delete parameters");
        }
        Matcher::checkFilter($data); // an invalid operator throws before the lock
        return $this->locks->withLock($dbname, true, function () use ($dbname, $data) {
            return $this->deleteUnlocked($dbname, $data);
        }, 'delete');
    }

    private function deleteUnlocked($dbname, $data)
    {
        if ($this->locks->bufferFlagged($dbname)) {
            $this->buffer->flushPendingBuffers($dbname);
        }
        if (!$this->segments->dbExists($dbname)) {
            return array("n" => 0);
        }
        $deleted = 0;
        foreach ($this->findFilter->segmentMatches($dbname, $data) as $segment => $records) {
            $deleted += $this->writer->deleteSegmentRecords($dbname, $segment, $records);
        }
        return array("n" => $deleted);
    }

    /**
     * Change the records matching a filter with update operators (docs/API.md "update()"); with
     * ['upsert' => true] insert one record when nothing matches
     * @param string $dbname
     * @param array $data [filter, operators]
     * @param array $options ['upsert' => bool]
     * @return array ['n' => matching records] (+ 'upserted' => the new record's key) or ['n' => 0, 'error' => message]
     * @throws \InvalidArgumentException for an invalid filter or option
     */
    public function update($dbname, $data, $options = [])
    {
        if ($this->txn !== null && !$this->txn['in']) {
            return $this->transaction->write($dbname, function () use ($dbname, $data, $options) {
                return $this->update($dbname, $data, $options);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        $upsert = $options === [] ? false : $this->upsertOption($options, 'update');
        $error = $this->updateError($data, $upsert, $set);
        if ($error !== null) {
            return array("n" => 0, "error" => $error);
        }
        return $this->refusable($dbname, function () use ($dbname, $data, $upsert, $set) {
            return $this->updateUnlocked($dbname, $data[0], $data[1], $upsert, $set);
        }, 'update');
    }

    /**
     * Add an amount to a field of the records matching a filter (decrement: subtract it): update() with "inc"
     * @return array As update()
     */
    public function increment($dbname, $filter, $field, $by, bool $decrement)
    {
        if ($this->txn !== null && !$this->txn['in']) {
            return $this->transaction->write($dbname, function () use ($dbname, $filter, $field, $by, $decrement) {
                return $this->increment($dbname, $filter, $field, $by, $decrement);
            });
        }
        if (!is_array($filter) || (!is_string($field) && !is_int($field))) {
            return array("n" => 0, "error" => "Please check your update parameters");
        }
        return $this->update($dbname, [$filter, ['inc' => [$field => $decrement ? UpdateOps::negated($by) : $by]]]);
    }

    /**
     * The upsert option of a write's options
     * @throws \InvalidArgumentException
     */
    public function upsertOption($options, string $method): bool
    {
        if ($options === []) {
            return false;
        }
        if (!is_array($options)) {
            throw new \InvalidArgumentException("noneDB: the options of {$method}() must be an array");
        }
        Configuration::checkNames($options, ['upsert'], 'option', " of {$method}()");
        return isset($options['upsert']) ? Configuration::optionBool('upsert', $options['upsert']) : false;
    }

    /**
     * Why update data can't be applied, or null: [filter (an array), operators] with valid operators; with upsert
     * the filter must not name "key"
     * @throws \InvalidArgumentException for an invalid filter (before any lock)
     */
    public function updateError($data, bool $upsert, &$set = null)
    {
        $set = null;
        if (!is_array($data) || !array_key_exists(0, $data) || !is_array($data[0]) || !array_key_exists(1, $data)) {
            return "Please check your update parameters";
        }
        $error = UpdateOps::check($data[1], $upsert, $set);
        if ($error === null && $this->io->encodeJson($data[1]) === false) {
            $error = "update data cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value)";
        }
        if ($error === null && $upsert && UpdateOps::filterNamesKey($data[0])) {
            $error = 'upsert filter cannot contain key';
        }
        if ($error === null) {
            Matcher::checkFilter($data[0]);
        }
        return $error;
    }

    /**
     * Why update operators can't be applied (UpdateOps::check(), a value JSON can't encode), or null
     */
    public function opsError($ops, bool $upsert)
    {
        $error = UpdateOps::check($ops, $upsert);
        if ($error === null && $this->io->encodeJson($ops) === false) {
            $error = "update data cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value)";
        }
        return $error;
    }

    /**
     * @param array|null|false $set The fields of the spec as UpdateOps::plainSet() gives them (false: not asked yet)
     */
    private function updateUnlocked($dbname, array $filter, array $ops, bool $upsert, $set = false)
    {
        if ($this->locks->bufferFlagged($dbname)) {
            $this->buffer->flushPendingBuffers($dbname);
        }
        $matched = 0;
        if ($this->segments->dbExists($dbname)) {
            foreach ($this->findFilter->segmentMatches($dbname, $filter) as $segment => $records) {
                $matched += count($this->applyOps($dbname, $segment, $records, $ops, $set));
            }
        }
        if ($matched > 0 || !$upsert) {
            return array("n" => $matched);
        }
        return array("n" => 0, "upserted" => $this->insertOne($dbname, UpdateOps::upsertRecord([$filter], $ops)));
    }

    /**
     * Apply update operators to records of one segment as read ([key => record]): the facade's and the query
     * builder's writes. Only the records that change are written. Caller holds the exclusive lock.
     * @param array|null|false $set The fields of the spec as UpdateOps::plainSet() gives them (false: not asked yet)
     * @return array [key => the record after the operators]
     * @throws WriteRejected
     */
    public function applyOps($dbname, $segment, array $records, array $ops, $set = false)
    {
        $after = [];
        $changed = [];
        if ($set === false) {
            $set = UpdateOps::plainSet($ops);
        }
        foreach ($records as $key => $record) {
            if ($set === null) {
                $new = UpdateOps::apply($record, $ops, "record {$key}");
            } else {
                // One "set" of top-level fields (what UpdateOps::apply() does with it, without the call)
                $new = array_replace($record, $set);
                if (array_key_last($new) !== 'key' && array_key_exists('key', $new)) {
                    $own = $new['key'];
                    unset($new['key']);
                    $new['key'] = $own;
                }
            }
            $after[$key] = $new;
            if ($new !== $record) {
                $changed[$key] = $new;
            }
        }
        if (!empty($changed)) {
            $this->writer->updateSegmentRecords($dbname, $segment, $changed, $records);
        }
        return $after;
    }

    /**
     * Insert one record directly (never through the write buffer): an upsert. Caller holds the exclusive lock.
     * @return int Its key
     * @throws WriteRejected when the database doesn't exist and autoCreateDB is off
     */
    public function insertOne($dbname, array $record)
    {
        $result = $this->writer->insertRecords($dbname, [$record]);
        if (isset($result['error'])) {
            throw new WriteRejected($result['error']);
        }
        return $result['keys'][0];
    }

    /**
     * Several writes of one database as one operation (docs/API.md "bulkWrite()"): every entry is checked first as
     * its own call would be; then they run in order under one exclusive lock, the write buffer flushed once first and
     * inserts written directly, each seeing the ones before it. A refusal or an exception undoes all of them.
     * @param array $ops list of ['insert', $data] | ['update', $filter, $operators, $options = []] | ['delete', $filter]
     * @return array ['results' => [the result of each entry]] or ['results' => [], 'error' => message, 'op' => index]
     * @throws \InvalidArgumentException for an invalid filter or option
     */
    public function bulkWrite($dbname, $ops)
    {
        if ($this->txn !== null && !$this->txn['in']) {
            return $this->transaction->write($dbname, function () use ($dbname, $ops) {
                return $this->bulkWrite($dbname, $ops);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        $check = 'Please check your bulkWrite parameters';
        if (!is_array($ops) || !array_is_list($ops)) {
            return ['results' => [], 'error' => $check, 'op' => null];
        }
        $entries = [];
        foreach ($ops as $i => $entry) {
            $counts = ['insert' => [2], 'update' => [3, 4], 'delete' => [2]];
            if (!is_array($entry) || !array_is_list($entry) || !is_string($entry[0] ?? null) || !isset($counts[$entry[0]])
                || !in_array(count($entry), $counts[$entry[0]], true)) {
                return ['results' => [], 'error' => $check, 'op' => $i];
            }
            if ($entry[0] === 'insert') {
                [$items, $error] = $this->validateInsertData($entry[1]);
                $entries[] = ['insert', $items];
            } elseif ($entry[0] === 'update') {
                $upsert = $this->upsertOption($entry[3] ?? [], 'bulkWrite');
                $error = $this->updateError([$entry[1], $entry[2]], $upsert, $set);
                $entries[] = ['update', $entry[1], $entry[2], $upsert, $set];
            } else {
                $error = is_array($entry[1]) ? null : 'Please check your delete parameters';
                if ($error === null) {
                    Matcher::checkFilter($entry[1]);
                }
                $entries[] = ['delete', $entry[1]];
            }
            if ($error !== null) {
                return ['results' => [], 'error' => $error, 'op' => $i];
            }
        }
        if (empty($entries)) {
            return ['results' => []];
        }
        $at = null;
        return $this->refusable($dbname, function () use ($dbname, $entries, &$at) {
            if ($this->locks->bufferFlagged($dbname)) {
                $this->buffer->flushPendingBuffers($dbname);
            }
            $results = [];
            foreach ($entries as $at => $entry) {
                if ($entry[0] === 'insert') {
                    $result = $this->writer->insertRecords($dbname, $entry[1]);
                    if (isset($result['error'])) {
                        throw new WriteRejected($result['error']);
                    }
                } elseif ($entry[0] === 'update') {
                    $result = $this->updateUnlocked($dbname, $entry[1], $entry[2], $entry[3], $entry[4]);
                } else {
                    $result = $this->deleteUnlocked($dbname, $entry[1]);
                }
                $results[] = $result;
            }
            return ['results' => $results];
        }, 'bulkWrite', function (string $error) use (&$at) {
            return ['results' => [], 'error' => $error, 'op' => $at];
        });
    }

    /**
     * Run a write under the exclusive lock as one operation the data or the rules may refuse. A refusal
     * (WriteRejected) undoes it; as the outermost write of the database it comes back as $refused + ['error' =>
     * message] ($refused a callable: its result for the message), or (no $refused) as a RuntimeException
     * WRITE_REJECTED. Inside another write of the database it propagates, so that write is undone as a whole.
     * @param array|callable|null $refused
     */
    public function refusable($dbname, callable $write, string $op, $refused = ['n' => 0])
    {
        try {
            return $this->locks->withLock($dbname, true, $write, $op);
        } catch (WriteRejected $e) {
            if ($this->scope->inWriteScope($dbname)) {
                throw $e; // a write nested in one of this database: the outer one decides (its scope is still open)
            }
            if ($refused === null) {
                throw new \RuntimeException('noneDB: ' . $e->getMessage(), \noneDB::WRITE_REJECTED, $e);
            }
            return is_callable($refused) ? $refused($e->getMessage()) : $refused + ['error' => $e->getMessage()];
        }
    }
}
