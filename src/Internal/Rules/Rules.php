<?php

// The rules of a database (unique, schema, TTL): the rules file, setRules()/getRules(), the check of every write

namespace noneDB\Internal\Rules;

use noneDB\Internal\Core\WriteRejected;
use noneDB\Internal\Storage\Segments;
use noneDB\Internal\Storage\StoreRecord;

use function array_is_list, array_key_exists, array_keys, array_unique, array_values, count, file_exists,
file_get_contents, in_array, is_array, is_file, is_int, is_string, var_export;

/**
 * The file `rules` of the active generation (STORAGE_FORMAT.md §5.1): a sealed record, replaced atomically and
 * synced in both modes. Cached by path in metaCache, which a write of another process clears (refreshDbCaches()),
 * so every process applies the rules as they are; whether the file is there at all the writers ask first
 * (Segments::has(), cleared the same way): a database without rules needs no rules service. An invalid file stops every write (fail closed), never a read.
 * @internal
 */
final class Rules
{
    /** No rules */
    public const NONE = ['unique' => [], 'ttl' => null, 'schema' => null];

    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $autoCreateDB;
    private $metaCache;
    private $buffer;
    private $db;
    private $fieldIndex;
    private $fieldIndexApi;
    private $io;
    private $layout;
    private $locks;
    private $records;
    private $segments;
    private $ttl;
    private $unique;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->db, $this->fieldIndex, $this->fieldIndexApi, $this->io, $this->layout, $this->locks, $this->records, $this->segments, $this->ttl, $this->unique);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
        $k = $this->k;
        $this->autoCreateDB = &$k->autoCreateDB;
        $this->metaCache = &$k->metaCache;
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
        $this->db = null;
        $this->fieldIndex = null;
        $this->fieldIndexApi = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->segments = null;
        $this->ttl = null;
        $this->unique = null;
        $this->k = null;
        $this->rt = null;
    }

    /**
     * The rules of a database (NONE when it has none, or doesn't exist). Caller holds the lock.
     * @throws \RuntimeException FORMAT_DAMAGED for an invalid rules file, UNSUPPORTED_FORMAT for an unknown version
     */
    public function rulesOf($dbname): array
    {
        $rules = $this->load($dbname);
        if (is_string($rules)) {
            throw new \RuntimeException(
                "noneDB: the rules of database '{$dbname}' are " . ($rules === 'unsupported'
                ? 'of a version this library doesn\'t know' : 'damaged: setRules() writes them again'),
                $rules === 'unsupported' ? \noneDB::UNSUPPORTED_FORMAT : \noneDB::FORMAT_DAMAGED
            );
        }
        return $rules;
    }

    /**
     * The state of the rules file for reports (never throws): 'none', 'valid', 'invalid' or 'unsupported'
     */
    public function fileState($dbname): string
    {
        $rules = $this->segments->dbExists($dbname) ? $this->load($dbname) : self::NONE;
        return is_string($rules) ? $rules : ($rules === self::NONE ? 'none' : 'valid');
    }

    /**
     * The rules as the file holds them, cached: the rules, or 'invalid' / 'unsupported'
     * @return array|string
     */
    private function load($dbname)
    {
        // Cached by the file's path (in its generation): the entry goes with the database's caches when the database
        // changes generation or epoch, or is dropped; only an uncached database is looked for
        $path = $this->layout->genPath($dbname, 'rules');
        if (array_key_exists($path, $this->metaCache)) {
            return $this->metaCache[$path];
        }
        if (!$this->segments->dbExists($dbname)) {
            return self::NONE;
        }
        return $this->metaCache[$path] = $this->read($path);
    }

    /**
     * @return array|string
     */
    private function read($path)
    {
        if (!is_file($path)) {
            return self::NONE;
        }
        $record = StoreRecord::openRecord(@file_get_contents($path), 'rules');
        if ($record === null) {
            return 'invalid';
        }
        if (($record['v'] ?? null) !== 1) {
            return 'unsupported';
        }
        try {
            return self::normalize(['unique' => $record['unique'] ?? null, 'ttl' => $record['ttl'] ?? null, 'schema' => $record['schema'] ?? null]);
        } catch (\InvalidArgumentException $e) {
            return 'invalid'; // sealed, but not rules this library could have written
        }
    }

    /**
     * Rules as setRules() takes them, checked and completed (every member, in order)
     * @throws \InvalidArgumentException
     */
    private static function normalize($rules): array
    {
        if (!is_array($rules)) {
            throw new \InvalidArgumentException('noneDB: the rules must be an array');
        }
        \noneDB\Internal\Config\Configuration::checkNames($rules, array_keys(self::NONE), 'rule', ' of setRules()');
        $unique = $rules['unique'] ?? [];
        if (!is_array($unique) || !array_is_list($unique)) {
            throw new \InvalidArgumentException("noneDB: 'unique' must be a list of fields");
        }
        foreach ($unique as $field) {
            self::checkField($field, 'unique');
        }
        if (count(array_unique($unique)) !== count($unique)) {
            throw new \InvalidArgumentException("noneDB: 'unique' names a field twice");
        }
        $ttl = $rules['ttl'] ?? null;
        if ($ttl !== null) {
            if (!is_array($ttl) || array_keys($ttl) !== ['field', 'seconds'] && array_keys($ttl) !== ['seconds', 'field']) {
                throw new \InvalidArgumentException("noneDB: 'ttl' must be ['field' => field, 'seconds' => seconds]");
            }
            self::checkField($ttl['field'], 'ttl');
            if (!is_int($ttl['seconds']) || $ttl['seconds'] < 0) {
                throw new \InvalidArgumentException("noneDB: the seconds of 'ttl' must be a whole number of at least 0");
            }
            $ttl = ['field' => $ttl['field'], 'seconds' => $ttl['seconds']];
        }
        $schema = $rules['schema'] ?? null;
        if ($schema !== null) {
            Schema::check($schema);
        }
        return ['unique' => array_values($unique), 'ttl' => $ttl, 'schema' => $schema];
    }

    private static function checkField($field, string $rule): void
    {
        if (!is_string($field) || $field === '' || $field === 'key') {
            throw new \InvalidArgumentException("noneDB: '{$rule}' names a field that can't have a rule: " . var_export($field, true));
        }
    }

    /**
     * Replace the rules of a database: checked against its records first (nothing changes when they break one),
     * then the field indexes unique and TTL rules need, then the file
     * @return array ['ok' => true] or ['ok' => false, 'error' => message, 'violations' => count, 'keys' => [...]]
     * @throws \InvalidArgumentException for invalid rules
     */
    public function setRules($dbname, $rules)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        $rules = self::normalize($rules);
        return $this->locks->withLock($dbname, true, function () use ($dbname, $rules) {
            $this->buffer->flushPendingBuffers($dbname);
            if (!$this->segments->dbExists($dbname)) {
                if ($rules === self::NONE) {
                    return ['ok' => true]; // a database that doesn't exist has none
                }
                if (!$this->autoCreateDB) {
                    return ['ok' => false, 'error' => 'Database does not exist'];
                }
                $this->db->createDBUnlocked($dbname);
            }
            $refused = $this->unique->violations($dbname, $rules['unique']) ?? $this->schemaViolations($dbname, $rules['schema']);
            if ($refused !== null) {
                return ['ok' => false] + $refused;
            }
            $fields = $rules['unique'];
            if ($rules['ttl'] !== null) {
                $fields[] = $rules['ttl']['field'];
            }
            foreach (array_unique($fields) as $field) {
                if (!$this->fieldIndex->isFieldIndexed($dbname, $field)) {
                    $this->fieldIndexApi->createFieldIndexUnlocked($dbname, $field);
                }
            }
            $path = $this->layout->genPath($dbname, 'rules');
            if ($rules === self::NONE) {
                if (!$this->io->fsUnlink($path) && file_exists($path)) {
                    // still there: every other process would go on applying the rules this one had forgotten
                    throw new \RuntimeException("noneDB: cannot remove the rules of database '{$dbname}'");
                }
            } elseif (!$this->io->writeFileAtomic($path, StoreRecord::sealRecord(['magic' => 'NONEDB4', 'kind' => 'rules', 'v' => 1] + $rules), 'replace')) {
                throw new \RuntimeException("noneDB: cannot write the rules of database '{$dbname}'");
            }
            $this->metaCache[$path] = $rules;
            $this->segments->noteFile($dbname, Segments::RULES, $rules !== self::NONE);
            $this->io->fsUnlink($this->layout->genPath($dbname, 'ttl.next')); // due now: the next write looks
            return ['ok' => true];
        }, 'setRules');
    }

    /**
     * The rules of a database, as setRules() was given them (every member)
     */
    public function getRules($dbname)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withReadLock($dbname, function () use ($dbname) {
            return $this->rulesOf($dbname);
        });
    }

    /**
     * checkIntegrity()'s part (read-only, never throws): the state of the rules file and the records that break
     * the rules it holds
     * @return array ['ok' => bool, 'file' => 'none'|'valid'|'invalid'|'unsupported', 'violations' => [['rule' =>
     *               'unique'|'schema', 'error' => message, 'violations' => count, 'keys' => up to 10], ...]]
     */
    public function integrityReport($dbname): array
    {
        $file = $this->fileState($dbname);
        $violations = [];
        if ($file === 'valid') {
            $rules = $this->rulesOf($dbname);
            foreach (['unique' => $this->unique->violations($dbname, $rules['unique']), 'schema' => $this->schemaViolations($dbname, $rules['schema'])] as $rule => $found) {
                if ($found !== null) {
                    $violations[] = ['rule' => $rule] + $found;
                }
            }
        }
        return ['ok' => ($file === 'none' || $file === 'valid') && $violations === [], 'file' => $file, 'violations' => $violations];
    }

    /**
     * The records that break a schema, in key order
     * @return array|null ['error' => the first one's message, 'violations' => count, 'keys' => up to 10]; null: none
     */
    private function schemaViolations($dbname, $schema)
    {
        if ($schema === null) {
            return null;
        }
        $first = null;
        $count = 0;
        $keys = [];
        foreach ($this->segments->listSegments($dbname) as $segment) {
            foreach ($this->records->eachSegmentBatch($dbname, $segment) as $batch) {
                foreach ($batch as $key => $record) {
                    $violation = Schema::violation($schema, $record);
                    if ($violation !== null) {
                        $first = $first ?? "schema: record {$key}: {$violation}";
                        $count++;
                        if (count($keys) < 10) {
                            $keys[] = $key;
                        }
                    }
                }
            }
        }
        return $first === null ? null : ['error' => $first, 'violations' => $count, 'keys' => $keys];
    }

    /**
     * True when a rule uses the field (its field index can't be dropped)
     */
    public function usesField($dbname, $field): bool
    {
        $rules = $this->rulesOf($dbname);
        return in_array((string)$field, $rules['unique'], true) || ($rules['ttl']['field'] ?? null) === (string)$field;
    }


    /**
     * Check records about to be written against the rules, before anything is appended: the schema, unique values,
     * and (TTL) the due time of the next purge. Caller holds the exclusive lock.
     * @param array $old [key => record as read] (an update) or [] (an insert)
     * @param array $new [key => record] (an update) or [position => record] (an insert: messages say "#position")
     * @throws WriteRejected
     */
    public function checkWrite($dbname, array $old, array $new, bool $insert): void
    {
        // Every write passes here: the cached rules first (load() without its calls), rulesOf() for the rest
        $rules = $this->metaCache[$this->layout->genPath($dbname, 'rules')] ?? null;
        if ($rules === self::NONE) {
            return;
        }
        if (!is_array($rules)) {
            $rules = $this->rulesOf($dbname); // not cached yet, or damaged (it throws)
            if ($rules === self::NONE) {
                return;
            }
        }
        if ($rules['schema'] !== null) {
            foreach ($new as $k => $record) {
                $violation = Schema::violation($rules['schema'], $record);
                if ($violation !== null) {
                    throw new WriteRejected('schema: record ' . ($insert ? "#{$k}" : $k) . ": {$violation}");
                }
            }
        }
        if ($rules['unique'] !== []) {
            $this->unique->check($dbname, $rules['unique'], $old, $new, $insert);
        }
        if ($rules['ttl'] !== null) {
            $this->ttl->noteWrites($dbname, $rules['ttl'], $new);
        }
    }
}
