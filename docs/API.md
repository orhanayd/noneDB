# noneDB API Reference

Every public method of noneDB 4.1.0. The query builder (`$db->query()`) is in [QUERY.md](QUERY.md), the spatial
queries in [SPATIAL.md](SPATIAL.md), the settings in [CONFIGURATION.md](CONFIGURATION.md).

**Database names** may contain `A-Z a-z 0-9`, space, `'` and `-`. Anything else throws
`InvalidArgumentException`, a line feed at the end too; a name is never changed silently. `"0"` is a valid name.
`checkDB()` answers `false` for `''`, `null` and `false` without throwing.

**Locking.** An operation locks its database for its whole duration: shared for reads, exclusive for writes.
A read of a database that does not exist takes no database lock (only the store's, shared) and creates nothing. Joins lock every database of the
query at once; `transaction()` locks every database it names, exclusively, until its callback is done
([Transactions](#transactions)). Waiting longer than `lockTimeout` seconds throws `RuntimeException` with code
`noneDB::LOCK_FAILED`.

**A write that throws or is refused leaves no record of itself behind.** When a write (`insert()`, `update()`,
`increment()`, `bulkWrite()`, `delete()`, `purgeExpired()` or a query builder write) throws, or the data or the
rules refuse it, the lines it appended are cut back, together with writes nested in it on the same database
(from an error handler, for example). The details:
- Records flushed from the write buffer before the call's own writes stay written: they were acknowledged.
- In a sharded database the keys it reserved stay used and the shards it created stay listed, empty: the next
  insert gets a later key.
- Work a write triggers after it committed (compaction, the switch to shards, a buffer flush) is not part of
  it. If that work fails, the write still succeeds; the failure is logged (`deferred-failed`) and the work runs
  again later.
- Operations that replace or remove files (`dropDB()`, `compact()`, `convertToSharded()`, `restore()`), and
  `backup()`, refuse to run inside a write of the same database from the write's first step, before its first append
  too (a value's `jsonSerialize()` runs there): `LogicException`, no file touched. Call them after the write.
- The outcomes of a write are in [DURABILITY.md](DURABILITY.md) §2: committed, rolled back, or unknown
  (`noneDB::OUTCOME_UNKNOWN`).
- All of this is about a write that fails in a process that lives on. A process that is killed in the middle of
  a call that writes several records may leave a part of it, with two exceptions that are all or nothing then
  too: `bulkWrite()` and everything inside `transaction()` ([Transactions](#transactions)).

**Options are the documented ones.** A method that takes an options array (`update()`, `findOneAndUpdate()`,
`createSpatialIndex()`, `withinDistance()`, `nearest()`, `restore()`, `migrateKey()`, `registerKey()`, `repairStore()`)
accepts exactly the
options its section names, of the types it names. Anything else is an `InvalidArgumentException` before the method
does anything, also from the static key maintenance methods: the message names the option, suggests the one it was
probably meant to be, and lists them. A misspelled `abort` can't let a rotation go on.

The examples below run in order against one store (CI runs them).

```php
$db = new noneDB(); // reads .nonedb (CONFIGURATION.md)
```

---

## Contents

1. [Databases](#databases)
2. [Records](#records)
3. [Rules: unique values, schema, expiry](#rules-unique-values-schema-expiry)
4. [Transactions](#transactions)
5. [Aggregation and helpers](#aggregation-and-helpers)
6. [Sharding and compaction](#sharding-and-compaction)
7. [Field indexes](#field-indexes)
8. [Spatial indexes](#spatial-indexes)
9. [Write buffer](#write-buffer)
10. [Durability, integrity and metrics](#durability-integrity-and-metrics)
11. [Backup and restore](#backup-and-restore)
12. [Key maintenance](#key-maintenance)
13. [Static helpers](#static-helpers)
14. [Errors](#errors)

---

## Databases

### createDB() / checkDB()

```php
$db->createDB("users");   // true: created
$db->createDB("users");   // false: it exists
$db->checkDB("users");    // true; creates a missing database when autoCreateDB is on, else false
```

### getDBs()

```php
$db->getDBs(false);       // ["users"]: names only, sorted
$db->getDBs(true);        // [["name" => "users", "createdTime" => 1793291271, "size" => "0 B"], ...]
$db->getDBs("users");     // ["name" => "users", "createdTime" => 1793291271, "size" => "0 B"]; false when missing
```

Only the databases of this instance's `secretKey` are listed. `size` is the size of the data files, with a
comma as decimal separator (`"2,5 KB"`). A database whose directory holds shard files its shard list doesn't
name lists them as `orphanFiles` (set aside as `*.orphan.{YmdHis}`, never deleted automatically).

### dropDB()

```php
$db->createDB("old");
$db->dropDB("old");       // ["success" => true, "files" => 5]
$db->dropDB("old");       // ["success" => false, "files" => 0, "error" => "Database does not exist"]
```

Removes every file of the database except its lock file (STORAGE_FORMAT.md §8.2).

---

## Records

### insert()

```php
$db->insert("users", ["name" => "John", "email" => "john@example.com"]);   // ["n" => 1, "keys" => [0]]
$db->insert("users", [["name" => "Jane", "age" => 31], ["name" => "Ali", "age" => 27]]); // ["n" => 2, "keys" => [1, 2]]
$db->insert("users", ["name" => "Ayşe", "address" => ["city" => "Istanbul"]]);   // ["n" => 1, "keys" => [3]]
```

`keys` are the keys the records got, in order; the keys of one call are consecutive. With the write buffer on
(`bufferEnabled`) a record gets its key when the buffer is flushed, and the result is `["n" => N]` only.

Invalid input returns an `error` and writes nothing:

```php
$db->insert("users", ["key" => 5]);         // ["n" => 0, "error" => "You cannot set key name to key"]
$db->insert("users", "not an array");       // ["n" => 0, "error" => "insert data must be array"]
$db->insert("users", []);                   // ["n" => 0, "error" => "insert data must not be empty"]
$db->insert("users", [0 => ["a" => 1], "name" => "x"]); // "insert data must be either one record or a list of records"
$db->insert("users", ["v" => NAN]);         // "insert data cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value)"
```

Keys are assigned in order and **never reused or changed**: not by a delete, not by `compact()`, not by a
`restore()` of an older backup. Floats keep their type (`2.0` reads back as `2.0`).

### find()

```php
$db->find("users", 0);                       // every record
$db->find("users", ["name" => "John"]);      // by field
$db->find("users", ["name" => "Jane", "age" => 31]); // several fields: all must match
$db->find("users", ["key" => 0]);            // by key
$db->find("users", ["key" => [0, 1, 2]]);    // by keys, in this order
$db->find("users", ["age" => ['$gte' => 30]]);                       // Jane: operators
$db->find("users", ['$or' => [["name" => "Ali"], ["age" => 31]]]);   // Jane, Ali
$db->find("users", ["address.city" => "Istanbul"]);                  // Ayşe: a path into a nested array
$db->find("users", ["key" => ['$gt' => 1]]);                         // the records of keys 2 and 3
```

**Filters** (the same in every method that takes one: `find()`, `count()`, `sum()` and the other aggregates,
`update()`, `increment()`, `delete()`, `bulkWrite()`, and the query builder's `where()`):
- `field => value`: the field must exist in the record and be **identical** (`===`): `"25"` does not match
  `25`; `null` matches only a field that exists with the value `null`; arrays must be equal as a whole;
- `field => [operators]`: an array whose keys all start with `$` is a set of operators that must all hold
  (`["age" => ['$gte' => 18, '$lt' => 65]]`): `$eq` `$ne` `$gt` `$gte` `$lt` `$lte` `$in` `$nin` `$exists`
  `$like` `$regex` `$contains` `$all` `$size` `$elemMatch` `$type` `$mod` `$not`, described in
  [QUERY.md](QUERY.md#operators). An unknown operator, or an array mixing `$` keys with others, throws
  `InvalidArgumentException`. To find an array value with `$` keys, compare with `['$eq' => [...]]`;
- `'$or' => [filter, ...]`, `'$and' => [...]`, `'$nor' => [...]`: any, all or none of the filters match. These
  three are the only special names; any other name is a field;
- a name with dots is a **path** into nested arrays: `"address.city"`, `"tags.0"` (the first element of a list).
  A record with a top-level field of that very name (dots included) is matched on that field. A path does not
  look into each element of a list (`"items.price"` finds nothing on a list of items: use `$elemMatch`);
- `key` takes an integer, a digit string or a list of them, and is combined with the other fields (AND); with
  operators (`["key" => ['$gte' => 100]]`) it compares the integer key;
- `[]` selects every record. `find()` (and `count()`, `sum()`, `first()`, ...) also take an integer (normally
  `0`) or `null` for every record. Any other non-array filter matches nothing: `find()` returns `false`,
  `count()`/`sum()`/`avg()` 0, `min()`/`max()`/`first()`/`last()` `null`, `exists()`/`between()` `false`.

Records come back with their `key`, in key order (or in the order of a `key` list). A database that does not
exist gives `[]` (`false` with `autoCreateDB` off); a read never creates one.

### update()

```php
$db->update("users", [["name" => "John"], ["set" => ["active" => true]]]);       // ["n" => 1]
$db->update("users", [["key" => [0, 1]], ["set" => ["status" => "checked"]]]);
$db->update("users", [[], ["set" => ["updated_at" => time()]]]);                 // every record
$db->update("users", [["name" => "Jane"], ["inc" => ["logins" => 1], "push" => ["tags" => "admin"]]]);
$db->update("users", [["name" => "Ayşe"], ["set" => ["address.zip" => "34000"], "unset" => ["status"]]]);
$db->update("users", [["email" => "new@example.com"], ["set" => ["name" => "New"]]], ["upsert" => true]);
// ["n" => 0, "upserted" => 4]
```

The first element is a filter, the second the changes: one or more operators, each with an array of fields
(paths) other than `key`:

| Operator | Example | Effect on each matching record |
|---|---|---|
| `set` | `["set" => ["a" => 1, "b.c" => 2]]` | write the values; a path creates the levels it needs |
| `unset` | `["unset" => ["a", "b.c"]]` | remove the fields (an element of a list becomes `null`: a list keeps its length) |
| `rename` | `["rename" => ["old" => "new"]]` | move a field's value to another name |
| `inc` / `mul` | `["inc" => ["n" => 1]]`, `["mul" => ["price" => 1.5]]` | add / multiply; a missing field gets the amount / `0` |
| `min` / `max` | `["max" => ["best" => 90]]` | write the value when it is below / above the field (the order of `sort()`) or the field is missing |
| `push` | `["push" => ["tags" => "x"]]`, `["push" => ["log" => ['$each' => [1, 2], '$slice' => -10]]]` | append to a list (a missing field becomes one); `$slice` keeps the first n or the last −n |
| `addToSet` | `["addToSet" => ["tags" => ['$each' => ["a", "b"]]]]` | append the values the list doesn't hold (`===`) |
| `pull` | `["pull" => ["tags" => "x"]]`, `["pull" => ["tags" => ['$in' => ["a", "b"]]]]` | remove every equal element |
| `pop` | `["pop" => ["queue" => -1]]` | remove the last (`1`) or the first (`-1`) element |
| `setOnInsert` | `["setOnInsert" => ["created" => 1700000000]]` | only when an upsert inserts |

- The operators apply in the order of the table. A path may appear once across all of them: `a` and `a.b`
  conflict (`update paths conflict: 'a' and 'a.b'`).
- Each matching record is read, changed and written under one exclusive lock: concurrent `inc`s are never lost.
  A record is written only when it changes; `n` is the number of matching records.
- Refused before anything is read, `["n" => 0, "error" => ...]`: a wrong shape (`Please check your update
  parameters`), `unknown update operator 'x'`, `inc needs a finite number for 'n'`, a value JSON can't encode
  (`update data cannot be encoded as JSON (invalid UTF-8, NAN/INF or unsupported value)`).
- Refused by a record, the whole call undone: `inc: 'name' of record 0 is not a number`, `inc: 'n' of record 0
  overflows` (an integer result outside the integer range), `cannot set 'a.b' of record 3: 'a' is not an object`,
  and the rules of the database (below).
- **Upsert** (`["upsert" => true]`): when nothing matches, one record is inserted: the filter's plain values and
  `$eq`s (a path nested), then `setOnInsert`, then the operators. The result is `["n" => 0, "upserted" => key]`.
  A filter with `key` is refused (`upsert filter cannot contain key`). Under one exclusive lock: two processes
  upserting the same filter insert one record.
- The `set` form of 4.0 is the `set` operator: `[$filter, ["set" => $fields]]` works as it did (a dotted name is
  now a path: CHANGES.md), and an empty
  `set` changes nothing and returns the number of matching records.

### increment() / decrement()

```php
$db->increment("users", ["name" => "Jane"], "logins");          // ["n" => 1]: logins + 1
$db->increment("users", ["name" => "Jane"], "score", 2.5);      // a missing field gets the amount
$db->decrement("users", ["name" => "Jane"], "logins", 1);
```

`update($db, [$filter, ["inc" => [$field => $by]]])`, and with `-$by`: every matching record, atomically.

### bulkWrite()

```php
$db->bulkWrite("users", [
    ["insert", ["name" => "Zeynep", "age" => 22]],
    ["update", ["name" => "Zeynep"], ["inc" => ["age" => 1]]],
    ["delete", ["name" => "New"]],
]);
// ["results" => [["n" => 1, "keys" => [5]], ["n" => 1], ["n" => 1]]]
```

Entries: `["insert", $data]`, `["update", $filter, $changes, $options]` (options as `update()`), `["delete",
$filter]`. Each is checked first as its own call would be; an invalid one writes nothing:
`["results" => [], "error" => "...", "op" => 1]` (`op` the index of the entry). Then all run in order under one
exclusive lock, inserts written directly (never through the write buffer); when one is refused or throws, all of
them are undone (a refusal: the same answer with its `op`).

A `bulkWrite()` is all or nothing when the process is killed, too: whatever the moment, the database then holds
every entry's effect or none (the next session of any process sees to that before it does anything else:
[Transactions](#transactions), "After a crash"). Inside `transaction()` it is a part of the transaction, and a
refusal throws there like every refused write.

### delete()

```php
$db->delete("users", ["name" => "Ali"]);     // ["n" => 1]
$db->delete("users", ["key" => [99]]);       // ["n" => 0]
$db->delete("users", 0);                     // ["n" => 0, "error" => "Please check your delete parameters"]
```

`delete("users", [])` deletes every record: an empty filter matches everything.

---

## Rules: unique values, schema, expiry

```php
$db->setRules("accounts", [
    "unique" => ["email"],
    "schema" => [
        "required" => ["email"],
        "fields" => [
            "email" => ["type" => "string", "pattern" => '^[^@\s]+@[^@\s]+$'],
            "age" => ["type" => ["int", "null"], "min" => 0, "max" => 150],
        ],
    ],
    "ttl" => ["field" => "expiresAt", "seconds" => 0],
]);                                                                   // ["ok" => true]
$db->insert("accounts", ["email" => "a@example.com", "age" => 30]);   // ["n" => 1, "keys" => [0]]
$db->insert("accounts", ["email" => "a@example.com"]);
// ["n" => 0, "error" => "unique: 'email' already holds \"a@example.com\""]
$db->insert("accounts", ["email" => "b@example.com", "age" => -1]);
// ["n" => 0, "error" => "schema: record #0: 'age' must be at least 0"]
$db->insert("accounts", ["email" => "c@example.com", "expiresAt" => time() - 60]);  // ["n" => 1, "keys" => [1]]
$db->exists("accounts", ["email" => "c@example.com"]);  // false: it had expired, the write itself purged it
$db->purgeExpired("accounts");   // ["n" => 0]: nothing else has expired
$db->getRules("accounts");       // ["unique" => ["email"], "ttl" => ["field" => "expiresAt", "seconds" => 0], "schema" => [...]]
```

`setRules()` replaces every rule of a database (`[]` removes them). Records already there are checked first;
when one breaks a new rule nothing changes: `["ok" => false, "error" => ..., "violations" => N, "keys" => [the
first 10]]`. Every write (inserts, updates, upserts, `bulkWrite()`, the query builder's writes) checks the rules
under the database's exclusive lock; a refused write changes nothing and answers its `error` (the query
builder's `findOneAndUpdate()` throws `RuntimeException` `WRITE_REJECTED`).

- **unique**: no two records hold the same value at any of these paths. Values are compared by type (`1`,
  `1.0` and `"1"` differ); `null` and a missing field are not constrained; an array value is refused. The paths
  get a field index (`setRules()` creates it; `dropFieldIndex()` refuses while a rule uses it). Inserts into a
  database with unique values skip the write buffer.
- **schema**: `required` paths (a `null` value counts as there); per path in `fields`: `type` (`string`, `int`,
  `float`, `number`, `bool`, `null`, `array` for a list, `object`; an empty array is both an array and an
  object), `enum`, `min`/`max` (numbers), `minLength`/`maxLength` (characters), `minItems`/`maxItems`, `pattern`
  (a regular expression without delimiters, case-sensitive); `"additional" => false` refuses top-level fields
  neither list names. A constraint applies when the path is there.
- **ttl**: a record expires when its field, a Unix time in seconds (int or float), plus `seconds` is at or
  before now; other values never expire. `purgeExpired()` deletes the expired records. A write that appends
  data also purges a part of them when they are due (at most 10 000 records per write, segment by segment), so a busy
  database stays clean; a quiet one needs `purgeExpired()` from a cron job ([OPERATIONS.md](OPERATIONS.md)).
  Reads don't hide expired records: filter them (`["expiresAt" => ['$gt' => time()]]`) when it matters. The field
  gets a field index, as a unique path does (`setRules()` creates it; `dropFieldIndex()` refuses while the rule is
  there).

The rules live in the database ([STORAGE_FORMAT.md](STORAGE_FORMAT.md) §5.1) and go with backups, restores and
the switch to shards. noneDB 4.0.0 doesn't know them: don't let a 4.0.0 process write a database that has
rules. A damaged rules file stops writes and `getRules()` with `FORMAT_DAMAGED` (reads go on, `checkIntegrity()`
reports it); `setRules()` replaces it.

---

## Transactions

```php
$db->insert("wallets", [["owner" => "ada", "balance" => 100], ["owner" => "bo", "balance" => 20]]);

$receipt = $db->transaction(["wallets", "ledger"], function (noneDB $db) {
    $db->increment("wallets", ["owner" => "ada"], "balance", -30);
    $db->increment("wallets", ["owner" => "bo"], "balance", 30);
    return $db->insert("ledger", ["from" => "ada", "to" => "bo", "amount" => 30])["keys"][0];
});
// 0, the key of the ledger line: both balances changed and the line is written, or nothing is

try {
    $db->transaction(["wallets", "ledger"], function (noneDB $db) {
        $db->increment("wallets", ["owner" => "bo"], "balance", -500);
        if ($db->first("wallets", ["owner" => "bo"])["balance"] < 0) {
            throw new DomainException("not enough money");   // sees its own write, and takes it back
        }
        $db->increment("wallets", ["owner" => "ada"], "balance", 500);
    });
} catch (DomainException $e) {
    $db->first("wallets", ["owner" => "bo"])["balance"];      // 50, as before
}
```

`transaction(array $databases, callable $fn)` runs `$fn($db)` with every database of `$databases` locked
exclusively and returns what the callback returns. Everything the callback writes is committed together or not at
all: when it throws, when a write is refused, and when the process is killed at any point.

- **The databases are named first.** At least one name, none twice; a list that is empty, has a duplicate or holds
  an invalid name throws `InvalidArgumentException` before anything is locked. The order means nothing: the locks
  are taken in an order of their own, so two transactions that name the same databases the other way round
  can't block each other for ever. One `lockTimeout` covers all the locks together; when one can't be had in
  time the call throws `LOCK_FAILED`, nothing was written and every lock is released again.
- **A database that doesn't exist** is locked as well. The callback's first write creates it, as a write outside
  a transaction does; a creation is not undone by a rollback (an empty database stays). With `autoCreateDB` off
  the write is refused as outside.
- **The write buffer** of every named database is flushed before the callback runs (buffered records were
  acknowledged: they are committed on their own). Inside the callback inserts are written directly and return
  their `keys`.
- **Allowed inside**, on the named databases: every read (`find()` and the other facade reads, the query builder
  with `aggregate()`, `cursor()`, `chunk()` and joins among the named databases) and every write of records
  (`insert()`, `update()` and upserts, `increment()`, `decrement()`, `delete()`, `bulkWrite()`, `purgeExpired()`,
  and the query builder's `update()`, `modify()`, `upsert()`, `increment()`, `decrement()`, `delete()`,
  `removeFields()`, `findOneAndUpdate()`, `findOneAndDelete()`). Reads see what the transaction has written so
  far; unique values and the schema hold against it.
- **Refused inside** with `LogicException`, and nothing changes: another `transaction()`; any read or write of a
  database that was not named, or of another store (another `dbDir` or key); a write through an instance whose
  `durability` is another one; `setRules()`; creating, dropping or rebuilding a field or spatial index;
  `rebuildIndex()`, `compact()`, `convertToSharded()`, `dropDB()`, `backup()`, `restore()`, `migrateKey()`,
  `registerKey()`, `repairStore()`. `transaction()` itself is refused the same way while the process holds a
  database lock (called from the `jsonSerialize()` of a value that is being written, for example). A refused
  call does not end the transaction.
- **Other instances.** The transaction belongs to the process, not to the instance it was called on: another
  instance of the same store with the same `durability`, used inside the callback, reads and writes as part of
  the transaction, under the same rules. Reads see what the transaction has written so far, whichever instance
  wrote it, also after `noneDB::disableStaticCache()` (instances with caches of their own); a rollback reaches
  what every instance of the process holds.
- **A write that fails ends it.** When a write of records throws inside the callback, or the data or the rules
  refuse it, the transaction can only be rolled back. A refused write throws there: a `RuntimeException` with
  the code `noneDB::WRITE_REJECTED` and the message `noneDB: ` followed by the text that `error` carries outside a
  transaction (no `["n" => 0,
  "error" => ...]` answers inside one). Whatever the callback does after that, also when it catches the exception
  and returns normally, `transaction()` rolls everything back and throws that first exception.

| What happened | `transaction()` | `getDurability()['lastOperation']['outcome']` |
|---|---|---|
| The callback returned and the commit point was passed | returns the callback's value | `committed` |
| The callback threw, or a write had failed | throws that exception | `rolled_back` |
| Durable mode: a sync the commit needs failed before the commit point | throws `DURABILITY_FAILED` | `rolled_back` |
| The undo could not finish (a file could not be cut back, or the state record not written) | throws the exception that caused the undo | `rolled_back`, with `pendingRecovery` true: the next session of any process finishes the undo before it reads or writes anything |
| Durable mode: the sync of the commit itself could not be confirmed | throws `OUTCOME_UNKNOWN` | `unknown` |
| Cleaning up after the commit failed | returns the callback's value (the event is in the recovery log) | `committed` |

- **One operation.** `lastOperation` of a transaction is `["op" => "transaction", "db" => the first database
  named, "dbs" => all of them, "outcome" => ..., "pendingRecovery" => false, ...]`; the writes inside are not
  operations of their own. A transaction that wrote nothing leaves the report as it was, and writes no byte to
  any file.
- **Work that follows a write** (an automatic compaction, the switch to shards, the purge of expired records)
  runs after the commit, database by database, and not at all after a rollback.
- **Keys.** In a database without shards the keys of rolled-back inserts are given again (the callback saw
  them: don't keep them); in a sharded database they stay unused.
- **While the callback runs** no other process reads or writes the named databases: they wait, and fail with
  `LOCK_FAILED` after their `lockTimeout`. Keep callbacks short, and out of them everything that waits (network
  calls, user input).

**After a crash.** A database that a killed process had written inside a transaction (or a `bulkWrite()`) that
was not yet committed is *pending*. Its next session, of any process and any kind (a read, a write, a join,
`backup()`, `restore()`, `dropDB()`, key maintenance), first puts it back: every file is cut back to its size
before the transaction (the bytes go to a quarantine file first, [getRecoveryLog()](#getrecoverylog) action
`txn-undo`), the index files written inside it are removed. Then the session goes on. A transaction over several
databases is committed for all of them at one moment; a database found pending after that moment is completed,
not undone. Whatever the moment of the kill, every database is as before the transaction or every database is as
after it. `checkIntegrity()`, `getMetrics()` and the query builder's `explain()` put nothing back: they report
the pending database as it is ([checkIntegrity()](#checkintegrity)). The file format and every step:
[STORAGE_FORMAT.md](STORAGE_FORMAT.md) §4.2.1 and §7.4; durable mode syncs `2F + 1` times for a transaction
that appends to F data files of one database ([DURABILITY.md](DURABILITY.md) §3.1), so a `bulkWrite()` of one
entry costs three syncs there where the single call costs one, and one of 1200 entries costs three as well.

**Not covered.** A call that writes several records outside `transaction()` (an `insert()` of a list, an
`update()` or `delete()` by filter) is undone when it throws, but a killed process may leave a part of it:
wrap it in a transaction when that matters. Performance mode promises nothing after a power loss, with or
without transactions ([DURABILITY.md](DURABILITY.md) §1). noneDB 4.0.0 knows no transactions: it answers every
call on a pending database with `MAINTENANCE_IN_PROGRESS` and changes nothing; see
[OPERATIONS.md](OPERATIONS.md) §9 before running both versions on one store.

---

## Aggregation and helpers

```php
$db->insert("orders", [["amount" => 120, "status" => "paid", "city" => "Izmir"],
                       ["amount" => 80, "status" => "open", "city" => "Ankara"],
                       ["amount" => 45, "status" => "paid", "city" => "Izmir"]]);
$db->count("orders", 0);                         // 3
$db->count("orders", ["status" => "paid"]);      // 2
$db->sum("orders", "amount");                    // 245
$db->sum("orders", "amount", ["status" => "paid"]); // 165
$db->avg("orders", "amount");                    // 81.666...
$db->min("orders", "amount");                    // 45
$db->max("orders", "amount");                    // 120
$db->distinct("orders", "city");                 // ["Izmir", "Ankara"]
$db->first("orders");                            // the record with the lowest key
$db->last("orders", ["status" => "paid"]);       // the paid record with the highest key
$db->exists("orders", ["city" => "Ankara"]);     // true
$db->between("orders", "amount", 50, 150);       // records with 50 <= amount <= 150
$db->between("orders", "amount", 50, 150, ["status" => "paid"]);
$db->like("users", "email", "example.com$");     // ends with
```

- `sum()` adds integers exactly (an `int` while the sum fits in one) and floats with a compensated sum
  (`0.1` ten times is `1.0`); numeric strings count as numbers, other values are skipped. `avg()` is always a
  `float` (`0.0` without numbers). A filter, a field path: `sum("orders", "total.net", ["status" => "paid"])`.
- `min()`/`max()` use the total order of `sort()`: missing/`null` < booleans < numbers < numeric strings (by
  number) < other strings (byte order) < arrays. `max([50, "10"])` is `"10"`.
- `distinct()` keeps the order of first appearance and tells types apart (`1`, `1.0` and `"1"` are three
  values); `null` and missing fields are left out.
- `like()`: only a leading `^` and a trailing `$` are special; case-insensitive with Unicode case folding
  (QUERY.md). Strings and numbers are matched; booleans, `null` and arrays never are.

Helpers on arrays of records:

```php
$records = $db->find("orders", 0);
$db->sort($records, "amount", "desc");   // stable, the total order above; false for a non-array
$db->sort($records, "total.net");        // by a field path, as filters read it
$db->limit($records, 2);                 // the first 2; false for invalid arguments
```

---

## Sharding and compaction

A database switches to the sharded layout once it has assigned `shardSize` keys (`shardingEnabled`, on by default):
shard N holds the keys `[N × shardSize, (N + 1) × shardSize)`. The shard size is fixed when the database is
created.

```php
$db->getShardInfo("orders");
// ["sharded" => false, "shards" => 0, "totalRecords" => 3, "shardSize" => 10000, "nextKey" => 3]
// sharded: ["sharded" => true, "shards" => 2, "totalRecords" => 5, "deletedCount" => 0, "shardSize" => 4, "nextKey" => 5]
// false when the database doesn't exist

$db->compact("orders");
// ["success" => true, "freedSlots" => 0, "totalRecords" => 3, "sharded" => false]
// sharded databases add "newShardCount"; a missing one: ["success" => false, "freedSlots" => 0, "status" => "database_not_found"]

$db->convertToSharded("orders"); // ["success" => true, "status" => "converted"] (or "already_sharded")
$db->isShardingEnabled();      // true
$db->getShardSize();           // 10000: the setting for databases created from now on
```

- `nextKey` is the key the next insert gets.
- `compact()` rewrites data files without deleted and superseded lines. Keys don't change; shards that became
  empty are removed, except the one of the newest key. Usually not needed: compaction runs by itself
  (`autoCompactThreshold`).
- `convertToSharded()` switches a database to the sharded layout now (a generation switch: STORAGE_FORMAT.md
  §5.2). A database that doesn't exist: `["success" => false, "status" => "database_not_found"]`.

---

## Field indexes

```php
$db->createFieldIndex("users", "email");     // ["success" => true, "indexed" => 1, "error" => null] (+ "shards" => N)
$db->hasFieldIndex("users", "email");        // true
$db->getFieldIndexes("users");               // ["fields" => ["email"], "sharded" => false]
$db->getKeysFromFieldIndex("users", "email", "john@example.com"); // [0]; null without an index
$db->rebuildFieldIndex("users", "email");    // as createFieldIndex()
$db->dropFieldIndex("users", "email");       // ["success" => true, "error" => null]; without one: "Index does not exist"
```

- `indexed` counts the records whose value can be indexed (a scalar or `null`). An index keeps values by type,
  as `find()` compares them with `===`: `1`, `1.0` and `"1"` are three values.
- A field name is any non-empty string except `key`; names that differ in letter case get their own indexes.
  A name with dots indexes the value at that path, as filters read it.
- An index always gives the results of a full scan. A write appends to the data file only; an index replays
  the lines after the bytes it covers when it is used.
- `getKeysFromFieldIndex()` takes a shard number as a fourth argument (sharded databases).

---

## Spatial indexes

```php
$db->insert("places", [["name" => "Galata", "loc" => ["type" => "Point", "coordinates" => [28.9741, 41.0256]]],
                       ["name" => "Kadikoy", "loc" => ["type" => "Point", "coordinates" => [29.0275, 40.9906]]]]);
$db->createSpatialIndex("places", "loc");    // ["success" => true, "indexed" => 2, "error" => null]
$db->createSpatialIndex("places", "loc");    // ["success" => false, "indexed" => 0, "error" => "Spatial index already exists for field 'loc'"]
$db->hasSpatialIndex("places", "loc");       // true (a shard number as third argument: that shard)
$db->getSpatialIndexes("places");            // ["loc"]
$db->rebuildSpatialIndex("places", "loc");   // dropped and made again from the data
$db->withinDistance("places", "loc", 28.97, 41.02, 2000);   // within 2 km, nearest first
$db->withinBBox("places", "loc", 28.9, 40.9, 29.1, 41.1);
$db->nearest("places", "loc", 28.97, 41.02, 1);             // [Galata with "_distance" => 711.37] (meters)
$db->withinPolygon("places", "loc", ["type" => "Polygon", "coordinates" => [[[28.9, 41.0], [29.0, 41.0], [29.0, 41.1], [28.9, 41.1], [28.9, 41.0]]]]);
$db->validateGeoJSON(["type" => "Point", "coordinates" => [200, 0]]); // ["valid" => false, "error" => "...", "type" => null]
$db->haversineDistance(28.97, 41.00, 28.98, 41.00);                    // 839.2 (meters)
$db->dropSpatialIndex("places", "loc");      // ["success" => true, "error" => null], also without an index
```

Records whose field is not valid GeoJSON are not indexed (`indexed` counts the others).
`createSpatialIndex($db, $field, ["nodeSize" => 16])` sets the R-tree node size (an integer of at least 4, default
32). `withinDistance()` takes `includeDistance` (bool, default false), `nearest()` takes `maxDistance` (meters, a
number or `null`) and `includeDistance` (bool, default true).
Options, rules and the query builder integration: [SPATIAL.md](SPATIAL.md).

---

## Write buffer

Off by default. With the buffer on, inserts go to a buffer file first and reach the data files in batches;
buffered records are flushed before the next read or write of the database, so they are always visible.

```php
$db->enableBuffering(true);
$db->isBufferingEnabled();          // true
$db->setBufferSizeLimit(1048576);   // bytes (at least 1 KB)
$db->setBufferCountLimit(10000);    // records (at least 10)
$db->setBufferFlushInterval(30);    // seconds, 0: no flush by time
$db->insert("events", ["type" => "login"]);
$db->getBufferInfo("events");       // ["enabled" => true, "sizeLimit" => ..., "countLimit" => ..., "flushInterval" => 30,
                                    //  "buffers" => ["main" => ["exists" => true, "size" => 17, "records" => 1]]]
$db->flush("events");               // ["success" => true, "flushed" => 1, "error" => null]
$db->flushAllBuffers();             // ["databases" => 0, "flushed" => 0]
$db->enableBuffering(false);
```

Buffered records get their keys when they are flushed, so a buffered insert returns `["n" => N]` without `keys`.
A buffered insert is durable once it returns, like a direct one (DURABILITY.md). Writes that must see every record
first skip the buffer: upserts, `bulkWrite()`, and inserts into a database with unique values (the buffer is flushed
before them). A schema is checked before a record enters the buffer.

---

## Durability, integrity and metrics

### getDurability()

```php
$db->getDurability();
// ["mode" => "performance",
//  "platform" => ["os" => "Linux", "durableSupported" => true, "notes" => []],
//  "lastOperation" => ["op" => "flush", "db" => "events", "outcome" => "committed", "required" => [], "completed" => [], "reason" => null],
//  "lastSyncError" => null,
//  "syncs" => ["file" => 7, "dir" => 7, "failed" => 0]]
```

The contract, the outcomes and every field: [DURABILITY.md](DURABILITY.md) §6. A transaction is one operation:
`"op" => "transaction"`, with `"dbs"` (every database it named) and `"pendingRecovery"`
([Transactions](#transactions)).

### checkIntegrity()

```php
$db->checkIntegrity("users");
// ["ok" => true, "database" => "users", "exists" => true, "segments" => 1, "lines" => 4, "records" => 4,
//  "badLines" => [], "tornTail" => [], "indexMismatches" => [], "bufferedRecords" => 0,
//  "pendingRecovery" => false, "transaction" => null, "quarantineFiles" => [], "recoveryLog" => [...],
//  "rules" => ["ok" => true, "file" => "none", "violations" => []]]
```

A full check of the database against its data, read-only: every line is decoded; the key index, the field and
spatial indexes of each segment, the global indexes of a sharded database and the shard list are compared with the
data. Nothing is created, changed, cut or flushed.
- `badLines`: `[segment, offset, length]` of lines that don't decode;
- `tornTail`: an unterminated last line (a crashed append), with its segment, offset and length;
- `indexMismatches`: entries that disagree with the data, and generations other than the active one. Each is
  `["segment" => ..., "index" => ..., "detail" => ...]`; `index` is `key`, `field F`, `spatial F`, `meta`,
  `generation`, or, in a sharded database, `global field F` / `global spatial F`: the global index would make a
  lookup skip that shard for a value or an area one of its records holds;
- `pendingRecovery`: the state record says recovery is due (the next read or write runs it): a crashed writer's
  journal, an interrupted creation or drop, or a transaction a killed process left;
- `transaction`: `null`, or the transaction the database's lock file still names: `["id" => "…", "state" =>
  "pending"]` when a process was killed inside it (`pendingRecovery` is true: the next read or write undoes or
  completes it), `"state" => "abandoned"` when noneDB 4.0.0's key maintenance ran over a pending one (its lines
  are data now and stay; [OPERATIONS.md](OPERATIONS.md) §9). `ok` is false with either;
- `quarantineFiles`, `recoveryLog`: the quarantine files and the newest 20 events;
- `rules`: the rules file (`none`, `valid`, `invalid`, `unsupported`) and the records that break its rules
  (written behind the rules' back, by noneDB 4.0.0 for example): `["ok" => false, "file" => "valid",
  "violations" => [["rule" => "unique", "error" => "...", "violations" => 1, "keys" => [7]]]]`.

`ok` is true when nothing above was found: no bad line, no torn tail, no index mismatch, no recovery due, a rules
file that is `none` or `valid`, and no record that breaks a rule. A broken rule or a rules file that can't be read
makes `ok` false although the data and its indexes are sound: look at `rules` then.

A damaged database and an interrupted generation switch throw `FORMAT_DAMAGED` here too; the next read or write
repairs what it can prove. `rebuildIndex()` repairs index mismatches.

### getRecoveryLog()

```php
$db->getRecoveryLog("users", 100);  // the newest 100 events, oldest first: [["t" => ..., "action" => ..., ...], ...]
```

| Action | What happened |
|---|---|
| `cut-tail`, `drop-line`, `drop-buffer` | Bytes removed from a data or buffer file, kept in a verified quarantine file (`quarantine`) |
| `salvaged`, `skip-line` | A damaged line found while an index was rebuilt: the record at its end was recovered, or the line skipped |
| `meta-rebuilt` | `shards.json` rebuilt from the shard files |
| `index-dropped` | An index that couldn't be rebuilt was dropped (queries scan; it is made again later) |
| `deferred-failed` | Work after a committed write failed; it runs again |
| `format-repaired` | FORMAT rewritten from the proof of CURRENT and the generation's metadata |
| `generation-recovered`, `generation-cleanup-failed` | An interrupted generation switch finished, or its obsolete generation couldn't be removed |
| `restore`, `foreign-restore` | A `restore()`, of the database's own backup or of another one with `force` |
| `txn-undo` | Bytes a transaction of a killed process had appended, cut off and kept in a verified quarantine file (`quarantine`) |
| `transaction-rolled-back`, `transaction-completed` | A pending transaction was undone, or (committed before the kill) completed |
| `transaction-abandoned`, `transaction-discarded` | A transaction that noneDB 4.0.0's key maintenance had left open was closed as it is; a `restore()` over a database whose pending transaction could not be verified threw the transaction away with the old generation |

Events never hold record values or key material. Reads never write the log: what a read found is listed
with `"persisted" => false` until a write session of the same process logs it.

### getMetrics()

```php
$db->getMetrics();          // ["process" => [...]]
$db->getMetrics("users");   // ["process" => [...], "database" => [...]]
```

Counters of the process (index cache hits, misses and evictions, index pages read, checkpoints, compactions,
lock waits and timeouts, recovery events, durability, the last `checkIntegrity()`) and a database's metadata
(identity, counters, sizes by class, state). Nothing is scanned or written. Every member:
[OPERATIONS.md](OPERATIONS.md) §1.

### rebuildIndex() / getIndexInfo()

```php
$db->rebuildIndex("users");  // ["success" => true, "totalRecords" => 4, "time" => "0.3ms"]
$db->getIndexInfo("users");  // ["exists" => true, "version" => 1, "created" => ..., "updated" => ..., "totalRecords" => 4,
                             //  "sharded" => false, "path" => ".../segments/main.kix"]; null when missing
```

`rebuildIndex()` makes the key indexes again from the data files, and the field and spatial indexes of every
segment and the global ones. Normal operation never needs it; it is a repair tool.

---

## Backup and restore

```php
$backup = __DIR__ . '/backups/users-' . date('Ymd-His'); // outside dbDir
$db->backup("users", $backup);
// ["database" => "users", "dir" => "/var/www/app/backups/users-20261029-142233", "databaseId" => "...", "generation" => 1,
//  "nextKey" => 6, "records" => 4, "bufferedRecords" => 0, "files" => 6, "bytes" => 1911]

$db->insert("users", ["name" => "after the backup"]);
$db->restore($backup, "users");
// ["database" => "users", "generation" => 2, "nextKey" => 7, "records" => 4, "bufferedRecords" => 0,
//  "target" => "present", "foreign" => false]
```

- `backup($db, $dir)` copies one database as it is at one moment into `$dir`: a directory outside `dbDir` that
  doesn't exist or is empty (0700, files 0600). `manifest.json` is written last; `store.json` is the store
  record, usable by `repairStore()`. Writers of the database wait while it runs, other databases don't; key
  maintenance fails with `MAINTENANCE_BUSY`. The buffer is copied, not flushed: nothing of the database is
  written.
- `restore($dir, $db, ['force' => false])` makes the backup the content of the database with one commit: after
  a crash it opens as it was or as restored. New records get keys above every key the database handed out
  (`nextKey` 7 above, not 6).
- A backup of another database is `RESTORE_REFUSED` unless `['force' => true]`, which loads it under this
  database's identity. An incomplete or damaged backup is always refused; nothing changes.
- `target`: `present`, `absent` (the database is created), or `damaged` (`restore()` is the way out of
  `FORMAT_DAMAGED`; the damaged generations are kept for inspection).

Procedures, the directory layout and the rules: [BACKUP_RESTORE.md](BACKUP_RESTORE.md).

---

## Key maintenance

Static methods for the store in a directory; each returns `success`, `error` and `code` instead of throwing,
and `storeManifest`: the complete store record (keep it; `repairStore()` restores it).

<!-- doctest: skip -->
```php
noneDB::registerKey($dbDir, $registeredKey, $newKey);
// ["success" => true, "storeManifest" => [...], "error" => null, "code" => null]

noneDB::migrateKey($dbDir, $oldKey, $newKey);             // ['abort' => true] undoes an interrupted one
// ["success" => true, "databases" => ["users", "orders"], "storeManifest" => [...], "error" => null, "code" => null]

noneDB::repairStore($dbDir, [$key1, $key2], ['manifest' => '/backups/users/store.json']);
// ["success" => true, "mode" => "manifest", "complete" => true, "storeManifest" => [...], "error" => null, "code" => null]
```

- `registerKey()` lets a second key open the store; `$registeredKey` must be registered already.
- `migrateKey()` rotates every database of `$oldKey` to `$newKey` (their directories are renamed; the contents
  don't change). Stop the application processes first: a database in use is `MAINTENANCE_BUSY` and nothing is
  written. An interrupted rotation is finished by running it again.
- `repairStore()` is only for a store whose two record copies are both invalid. With a manifest (a backup's
  `store.json`, a `storeManifest`) the record comes back complete; without one only
  `['confirmManualRebuild' => true]` rebuilds it from the given keys (`complete` false). Every database
  directory must belong to one of the keys.
- `['durability' => 'durable']` syncs every step as durable mode does.
- The options: `migrateKey()` `abort` (bool) and `durability`; `registerKey()` `durability`; `repairStore()`
  `manifest` (a file path or a store record array), `confirmManualRebuild` (bool) and `durability`.

Order of the steps and what happens after a crash: STORAGE_FORMAT.md §9; procedures: OPERATIONS.md.

---

## Static helpers

```php
noneDB::configExists();       // a .nonedb file was found
noneDB::getConfigTemplate();  // path of the template file, or null
noneDB::isDevMode();          // false
noneDB::clearStaticCache();   // drop the process's caches (tests; long-running workers after maintenance)
noneDB::disableStaticCache(); // each instance keeps its own caches
noneDB::enableStaticCache();
```

<!-- doctest: skip -->
```php
noneDB::setDevMode(true);     // no config file needed (development only)
noneDB::clearConfigCache();   // forget the loaded .nonedb (tests)
```

`noneDB::VERSION` (`'4.1.0'`) and `noneDB::STORAGE_FORMAT` (`4`): the library's version and the storage format it
reads and writes.

---

## Errors

Invalid input to a CRUD method returns an array with an `error` member (above). Wrong names, settings and
query operators throw `InvalidArgumentException`. States throw `RuntimeException` with a code:

| Code | Constant | Meaning |
|---|---|---|
| 3301 | `OUTCOME_UNKNOWN` | A failure after a commit point, or an undo that failed: read the state again; the next access recovers |
| 3302 | `LOCK_FAILED` | A lock was not taken within `lockTimeout`, or was lost |
| 3304 | `UNSUPPORTED_FORMAT` | `dbDir` holds files that are not noneDB 4 objects: migrate them (MIGRATION.md) or move them; also a rules file written by a newer noneDB (`checkIntegrity()`: `rules.file` `unsupported`; writes and `getRules()` stop, reads go on) |
| 3305 | `FORMAT_DAMAGED` | A store record, FORMAT, CURRENT or generation is damaged and can't be repaired with proof; the data files are kept |
| 3306 | `UNSUPPORTED_DURABILITY` | Durable mode on a platform that can't provide it (only Linux can) |
| 3307 | `DURABILITY_FAILED` | A sync durable mode requires failed before the commit point: rolled back |
| 3308 | `KEY_NOT_REGISTERED` | The configured `secretKey` is not registered for the store |
| 3309 | `MAINTENANCE_IN_PROGRESS` | Key maintenance or a migration is running or was interrupted (run it again) |
| 3310 | `RESTORE_REFUSED` | `restore()` refused the backup; nothing changed |
| 3311 | `MAINTENANCE_BUSY` | Maintenance found a database in use; nothing changed |
| 3312 | `WRITE_REJECTED` | The data or the rules refused a write of `findOneAndUpdate()` (the other writes answer the message in `error`), or any write of records inside `transaction()` (which is then rolled back); nothing changed |

`LogicException`: a file of a database written without its exclusive lock (a bug), a query builder write
together with `groupBy()`, `cursor()`/`chunk()` with `groupBy()`, `join()` or a spatial filter, a replacing operation inside an uncommitted write, serializing an
instance, and what a transaction refuses (a database it did not name, a nested `transaction()`, maintenance:
[Transactions](#transactions)). Other I/O failures are plain `RuntimeException`s.

```php
try {
    $db->restore('/nonexistent/backup', "users");
} catch (RuntimeException $e) {
    $e->getCode() === noneDB::RESTORE_REFUSED; // true
}
```
