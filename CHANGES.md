# noneDB Changelog

## v4.1.0 (2026-11-27)

### Atomic writes, transactions, rules and the query language of MongoDB

noneDB 4.1 adds what applications reach for most after `find()` and `insert()`: changes that read and write a record
under one lock (counters, upserts, job queues), transactions over several records and databases that hold when the
process is killed, rules the data must keep (unique values, a schema, expiry), and the query operators, paths,
aggregates and cursors of MongoDB, in the facade and the query builder alike. The storage format stays 4:
databases of noneDB 4.0.0 open as they are.

Two experiments on 4.0.0 show why. Four processes that each ran `first()` and then `update(v + 1)` 500 times ended
with 500 instead of 2000. Four processes that inserted 200 e-mails after an `exists()` check inserted 203 records.
With 4.1, `increment()` gives exactly 2000, and the upsert exactly 200 records.

---

### Upgrading from 4.0.0 (read first)

There is nothing to migrate: replace `noneDB.php`. A database 4.0.0 wrote is opened as it is, and reading it
rewrites none of its data files. A write buffer a 4.0.0 process left behind is taken over too: the first read or
write flushes it into the data file, as 4.0.0 itself does. The released 4.0.0 and this version
take turns on the same files in `tests/Differential/Release40CompatibilityTest.php`.

1. **Stop every 4.0.0 process first**, as for any new version. Above all, never let noneDB 4.0.0 write a
   database that has rules: it doesn't know them. It would write records that break them, switch the database to
   shards without its rules file, and back it up without it. `checkIntegrity()` of 4.1 finds such records.
2. **Field indexes of dotted names** (`address.city`) are built again once, at their first use: their files now
   say `v` 2. Every other index file is used as it is (a global spatial index is written again once, with the member
   `lv`: "Storage format and durability" below).
3. **Changed behaviour:**
   - **The facade's filters take operators.** A value whose keys all start with `$` is a set of operators:
     `find("users", ["age" => ['$gte' => 18]])` used to look for the array `['$gte' => 18]`. To find such an array,
     write `['$eq' => [...]]`. An unknown operator, or an array that mixes `$` keys with others, throws
     `InvalidArgumentException` (it matched nothing before). `["key" => ['$gt' => 5]]` compares the keys (before:
     the key 5). A list of keys (`["key" => [1, 2]]`) means what it did.
   - **`$or`, `$and` and `$nor`** at the top of a filter combine filters; they used to be field names. Every
     other name, also one starting with `$`, is still a field.
   - **Dotted names are paths** into nested arrays: in filters, `sort()`, `select()`, `groupBy()`, the
     aggregates, field indexes and writes. A record with a top-level field of that very name is read and written
     on that field, as before. So `update` with `set ['a.b' => 1]` writes `b` inside `a` when the record has no
     field `a.b`; so do `removeFields(['a.b'])` and `getKeysFromFieldIndex()`.
   - **`insert()` returns the keys**: `["n" => 2, "keys" => [7, 8]]`. A buffered insert gets its keys at the
     flush and returns `["n" => N]`.
   - **Sums are exact.** `sum()` adds integers exactly and returns an `int` while the sum fits in one (the
     query builder's `sum()` returned a `float`: 9007199254740993 came back as 9007199254740992.0); floats are
     added with a compensated sum (`0.1` ten times is `1.0`, it was 0.9999999999999999). `avg()` is always a
     `float`, in the facade too. A numeric string too large for a float (`"1e400"`) is not a number. `having()`
     adds the same way.
   - **An update writes only the records it changes.** `n` is still the number of matching records; an update
     that changes nothing writes nothing (the generation and `getDurability()['lastOperation']` stay).
   - **Messages:** an unknown update operator answers `unknown update operator 'x'` (was `Please check your update
     parameters`); the unknown-operator message of filters lists the new operators; a query builder write with
     `groupBy()` names every write in its `LogicException`.
   - **Reports:** `checkIntegrity()` compares the global indexes of a sharded database too: one that would make a
     lookup skip a shard for a value or an area a record of the shard holds is an index mismatch (`global field F`,
     `global spatial F`; `rebuildIndex()` repairs it).
   - **Reports:** `checkIntegrity()` has a `rules` member, and its `ok` is false when the rules file can't be read
     or a record breaks a rule; `getMetrics($db)['database']` has a `rules` member, and `bytes.metadata` counts the
     `rules` and `ttl.next` files. `checkIntegrity()` also has a `transaction` member (`null` unless a killed
     process left one).
4. **Transactions and noneDB 4.0.0.** A database that a killed 4.1 process left inside a transaction (or a
   `bulkWrite()`) answers every call of 4.0.0 with `MAINTENANCE_IN_PROGRESS` until a 4.1 process has opened it.
   Never run `migrateKey()` of 4.0.0 on such a store: it clears that mark without undoing the transaction, and
   4.1 can then only report it (`checkIntegrity()`: `transaction.state` `abandoned`), not take it back
   (docs/OPERATIONS.md §9).

---

### Atomic writes

- **Update operators** in `update()`, the query builder's new `modify()`, `upsert()` and `findOneAndUpdate()`, and
  `bulkWrite()`: `set`, `unset`, `rename`, `inc`, `mul`, `min`, `max`, `push` (with `$each`, `$slice`),
  `addToSet`, `pull` (with `$in`), `pop`, `setOnInsert` (docs/API.md "update()"). Each matching record is read,
  changed and written under the database's exclusive lock. Overflowing integers, a number operator on a value
  that is no number, a path through a scalar refuse the write; the whole call is undone.
- **Upsert** (`update(..., ["upsert" => true])`, builder `upsert()`): no match inserts one record built from the
  filter's equalities, `setOnInsert` and the operators.
- **`increment()` / `decrement()`** in the facade and the builder.
- **`findOneAndUpdate()` / `findOneAndDelete()`** (builder): the first record of the query, changed or deleted, and
  returned, under one lock: a job queue no two workers share.
- **`bulkWrite()`**: inserts, updates and deletes in order under one lock; when one is refused or throws, all of
  them are undone, and when the process is killed half-way the next session undoes them (below).
- **`noneDB::WRITE_REJECTED`** (3312): the `RuntimeException` code of a refused `findOneAndUpdate()` /
  `findOneAndDelete()`, and of every refused write inside a transaction; outside one the other writes answer the
  message in `error`.

### Transactions

- **`transaction($databases, $fn)`**: the callback runs with every named database locked exclusively, and what it
  writes is committed together or not at all: when it throws, when a write is refused (which throws
  `WRITE_REJECTED` inside a transaction and leaves it rollback-only), and when the process is killed at any
  point. Reads inside see the transaction's own writes; the rules hold against them. The result is the
  callback's value (docs/API.md "Transactions").
- **Several databases commit at one moment.** After a kill every database of a transaction is as before it or
  every one is as after it; the next session of any process, a read included, sees to that before it does
  anything else.
- **`bulkWrite()` is crash-atomic** in the same way: after a kill the database holds all of its entries or none.
- **Refused inside a transaction** (`LogicException`): a database that was not named, another store, a nested
  transaction, `setRules()`, the index methods, `rebuildIndex()`, `compact()`, `convertToSharded()`, `dropDB()`,
  `backup()`, `restore()`, key maintenance.
- **Reports**: `getDurability()['lastOperation']` of a transaction (`op` `transaction`, `dbs`,
  `pendingRecovery`); `checkIntegrity()` and `getMetrics()` show a pending transaction without touching it; the
  recovery log's `txn-undo`, `transaction-rolled-back`, `transaction-completed`, `transaction-abandoned`,
  `transaction-discarded`.
- **Limits:**
  - Durable mode syncs a transaction three times at least (its journal, its data, its commit): a `bulkWrite()`
    of one entry costs three syncs there where the single call costs one; one of many entries costs far fewer
    than the single calls (1200 updates of one segment: 3 syncs, not 1200).
  - A transaction keeps every other process out of its databases while its callback runs; they fail with
    `LOCK_FAILED` after `lockTimeout`. Locks are not fair: readers that never stop can keep a writer waiting.
  - Calls that write several records outside `transaction()` (`insert()` of a list, `update()` and `delete()` by
    filter) may still leave a part of themselves when the process is killed.
  - Performance mode promises nothing after a power loss. The undo after the restart may cut lines written in
    the last seconds before it (they are kept in quarantine).
  - Undoing the transaction of a killed process copies what it had written to quarantine: time and disk in
    proportion to that.
  - In a database without shards the keys of rolled-back inserts are given again; a sharded one leaves them
    unused.
  - The journal rests on the assumption the state record already rests on: one write of at most 384 bytes at the
    start of a file reaches the disk whole or not at all (it lies within one sector).

### Rules

`setRules($db, ["unique" => [...], "schema" => [...], "ttl" => [...]])`, `getRules()`, `purgeExpired()`:
- **unique**: no two records hold the same value (typed; `null` and missing values are free) at these paths;
  checked through field indexes under the write lock, so concurrent inserts never duplicate a value.
- **schema**: `required` paths; per path `type`, `enum`, `min`/`max`, `minLength`/`maxLength`,
  `minItems`/`maxItems`, `pattern`; `additional`.
- **ttl**: records expire at their time field plus `seconds`. `purgeExpired()` deletes them; writes purge what is
  due a part at a time (`ttl.next` remembers when). Reads don't hide expired records.
- `setRules()` checks the existing records first and changes nothing when one breaks a new rule. The rules are a
  checksummed file of the database's generation: they go with backups, restores and the switch to shards. A
  damaged file stops writes (`FORMAT_DAMAGED`), never reads; `checkIntegrity()` reports records that break the
  rules. `dropFieldIndex()` refuses a field a rule uses.

### Queries

- **The facade takes the builder's operators**, and both take new ones: `$all`, `$size`, `$elemMatch`, `$type`,
  `$mod`, `$not`, and `$or` / `$and` / `$nor` inside a filter. `$or` and `$and` use field indexes; one plan for
  both APIs.
- **Field paths**: `address.city`, `tags.0` everywhere a field name is taken (spatial fields excepted: they stay
  top-level names, docs/SPATIAL.md).
- **`aggregate()`**: several aggregates in one pass, per group with `groupBy()`, filtered by `having()`, sorted and
  sliced as rows; memory grows with the groups, not the records.
- **`cursor()` / `chunk()`**: the records of a query a batch at a time, with no lock held while the caller works;
  each record at most once, none inserted after the start. With `sort()` the cursor keeps only the sort values and
  keys of the matches, and past a budget sorts them in runs on disk (PHP's temporary directory) that it merges: a
  sort of 1,000,000 records through a cursor runs at PHP's default `memory_limit` of 128M (peak 81 MiB), where
  `sort()->get()`, which returns them all, can't.

### Writer priority

- **`writerPriority`** (setting, off by default): a writer that waits for a database's lock stops new readers, so
  readers that scan without pause can no longer keep writers out until `LOCK_FAILED` (in 4.0.0 too). 4 writers among 8
  nonstop readers of 3 000 records in 30 shards, 15 seconds: 1 write committed and 11 timed out without it, 1 778
  committed and none timed out with it.
  A turnstile per database, an empty file in `.nonedb-maintenance/turnstile/` (STORAGE_FORMAT.md §4.2.2), costs two
  more `flock()` calls per operation while the setting is on (about 7 µs: a warm read of one record by key a fifth to
  a third slower); off, nothing of it runs. **Every process that opens the store must use the same value** (web workers, CLI
  scripts, cron and queue workers): readers without it pass a waiting writer, and writers starve again (4 writers with
  it, 8 readers without it: 5 writes committed in 11 seconds, 8 timed out). noneDB 4.0.0 never looks at the files.

### Performance (docs/PERFORMANCE.md §9)

- Measured against the released 4.0.0 with the statistical performance gate, two runs of its 66 workloads on a quiet
  machine: 42 verified improvements, 21 without a verified change, no time regression. One finding: reading every record
  of 10,000 is 0.3–0.5 % slower. Two memory verdicts come from a 64 KiB step of PHP's own memory at the gate's starting
  point; the operations hold 592 and 1,040 bytes more.
- The default settings execute fewer PHP instructions per operation than 4.0.0: 10 % fewer for a find by key, 9 % for
  an insert, 7 % for a delete, 2 % for an update.
- In durable mode a `bulkWrite()` or `transaction()` syncs `2F + 1` times for one database however many entries it has:
  1,200 updates in one call took 17 ms where 1,200 single updates took 289 ms (Linux, a container's virtual disk).

### Fixes

- **A `dropDB()` that can't remove FORMAT was reported as committed.** It answers `success` false and withdraws its
  flag, and `getDurability()['lastOperation']` said `committed`: now `rolled_back`, with the answer's error as the
  reason (DURABILITY.md §2). Since 4.0.0.
- **The memo of checkpoint paths held up to 65 536 paths** (18–34 MiB in a worker that goes through many
  databases): now 4096 (ARCHITECTURE.md "Caches"). Since 4.0.0.
- **Migration tool: a whole-JSON data file a crash cut was migrated as an empty database** under
  `--rebuild-from-data` (it was read as JSONL without an index). It now stops as `AMBIGUOUS_SOURCE` with every option
  (MIGRATION.md §6.2). Since 4.0.0.
- **Migration tool: a relative `--dir` failed at the verification** when the tool did not run from its own directory
  (the engine it checks with resolves a relative `dbDir` against the entry script's directory), and left the journal
  open: the store answered `MAINTENANCE_IN_PROGRESS` until `--abort`. The tool now resolves `--dir` first. Since 4.0.0.
- **`tests/Performance/operator_benchmark.php`, `spatial_benchmark.php` and `performance_benchmark.php` failed** at
  their second dataset size ("the store record is missing"): they removed the files of their directory and left the
  database directories. They now empty it whole. Since 4.0.0.

- **Two instances with caches of their own in one lock session.** After `noneDB::disableStaticCache()`, a second
  instance used inside a `transaction()` callback (or inside a lock session another instance opened) was brought
  up to date once, not after every write of the first: the state record moves with a session's first write only.
  It could miss a later record of the transaction, and a write of it could cut that record off as an unfinished
  line (the bytes went to the quarantine, and the transaction committed without the record); after a rollback it
  could keep a key index of the lines that were undone and later write it as a checkpoint (a process that held
  nothing counted a record too many). Rules it set inside an operation of the other instance, after that
  operation's first append, were never seen by the other one (`getRules()` empty, a unique value accepted twice);
  and when its insert switched the database to shards, the other instance went on in the old layout (a read
  returned nothing, an update changed nothing, an insert threw). Now every call of an instance into an open
  session notes what it wrote, and when it leaves, a call that wrote is told to the other instances of the process
  that hold the database, as a write of another process is: a new epoch drops what they hold, the same epoch keeps
  what only grew, and none of them believes the state it was checked against again. The undo of a transaction or of
  a `bulkWrite()` drops what every instance holds of the database (ARCHITECTURE.md "Instances with caches of their
  own"). With the shared caches (the default) nothing of this runs, and nothing happened.
- **A rollback in the sharded layout cost more the more shards the database had.** A transaction that was rolled
  back, or a write refused after it wrote (a `bulkWrite()`, an update by filter over several shards), dropped
  everything the process held of the database and counted every shard again from its key index. The undo now drops
  and counts only the shards the write appended to, with the shard list and the global indexes; the key indexes and
  field indexes of the other shards stay. With 10 shards (`tests/Integration/RollbackCostTest.php`), the key indexes
  the undo and the reads after it looked at (a transaction) or loaded again (the others): a transaction that changed
  one record and threw 10 before, 1 now;
  a `bulkWrite()` refused after its first entry 12 before, 1 then and none now that the written shard's key index is
  kept too (the next entry); an update refused at its second shard 20 before, 2 at most now; a transaction whose
  insert made a new shard 13 before, 1 at most now. An undo of one changed record
  with 200 shards of 100 records took 47–61 ms before and 5 ms now, with 800 shards 232–252 ms before and 11 ms now,
  on a machine busy with other work, where a commit took about 1 ms (`build/evidence/V4.1/rollback-cost/`). A write
  that wrote to the buffer, or in which a flush, a compaction or the switch to shards ran, still forgets everything
  when it fails.
- **A rollback in the single layout cost more the larger the database.** The undo of a transaction or of a write
  refused after it wrote dropped the key index of the segment it wrote, in the single layout the database's only one
  (in the sharded layout the shards it wrote), and the next reads loaded it again and decoded it. The undo now keeps that index when the checkpoint on disk is the
  one it was made from (the bytes it covers) and ends at or before the cut, as a checkpoint of committed lines does: a
  body stays and the lines after the checkpoint are replayed on it; decoded arrays get back the entries of the keys
  the write touched, from the lines between the checkpoint and the cut and from the blocks of the checkpoint they are
  in (each block's crc checked), and are not decoded again. With 80 000 records
  (`build/evidence/V4.1/rollback-single/`, a machine busy with other work): the undo of a transaction 0.9–1.1 ms, the
  first read after it 0.6 ms and the next 0.1 ms, against 1.0–1.1, 5.5–6.3 and 71–79 ms before (a read after another
  process changed one record: 0.4 ms); a commit runs none of the new code (0.4–0.7 ms in both). A key index held as a
  body is always kept that way (its lines are replayed). A decoded one is still dropped and loaded again when the lines
  past the cuts of all the files the undo cuts are more than 64 KiB together (before its cuts the undo holds those
  bytes as they are and nothing more, and reads their lines after the cuts; one line at a time, it keeps only the
  entries of their keys), when the lines between its checkpoint and the cut are
  more than 1 MiB or one of them is damaged, when the checkpoint has the sparse layout (most keys deleted) or a block of
  it doesn't check, and in every case when the checkpoint is not there or not the index's (another process wrote one
  since). Whatever goes wrong while the undo reads those lines, it drops the indexes and undoes the write all the same.
  (A review found the first form of this holding the lines past the cuts as arrays, some 450 bytes a line, before it
  cut anything: a large refused update could run out of memory there and stay applied. Never released.)
- **A rolled-back write could leave an index of its lines behind.** A write of several steps (`bulkWrite()`, a
  write by filter over several shards) that built an index or wrote a checkpoint after its first append, and was
  then rolled back, left that file in place. A global field index made that way went on being used: a lookup
  could miss a record the rollback had restored, and a unique rule could accept its value a second time. A field
  index or a checkpoint of the rolled-back lines could be used again once later lines had the same length and the
  same end. A rollback now removes what the write derived from its appends. A full recovery (`J`) removes the
  global indexes and every checkpoint or index that covers more bytes than its segment has, and fails while it
  can't: it used to go on with a file it could not remove (DURABILITY.md §4, STORAGE_FORMAT.md §7.3).
- **A spatial query could miss a record after `compact()` removed an emptied shard** (in 4.0.0 too). The
  compaction wrote the global spatial index again without the removed shard, and with that vouched for the
  entries of the shards it had just replaced. A record that had moved before the compaction was then not found
  at its new place by `withinBBox()`, `withinDistance()` and the other spatial queries, until the shard's index
  was built again. The compaction now removes the global spatial index (the lookups make it again). A database
  that 4.0.0 compacted that way needs no step: a global spatial index that 4.0.0 wrote is used entry by entry,
  each checked against its shard, and written again once checked (STORAGE_FORMAT.md §6.5, header member `lv`).
- **A lookup could skip a shard the global field index had no room for yet** (in 4.0.0 too). A sharded database's
  global field index is made for a number of shards and of values per shard. When a lookup made the field index of
  a shard beyond that (the ninth, the seventeenth, … shard, or one with more values than the file has bits for), the
  shard was listed in the global index at once, but without its filter, which came only when the lock session
  ended. Every later lookup of that session then took the shard to hold no value: a unique rule accepted a value
  the shard held (an `insert()` of several records, a `bulkWrite()`), and an `update()` or `delete()` by that field
  later in the same `bulkWrite()` missed the shard's records. It happened in a process's first operations on the
  index, so in any web request. A shard's entry now always goes with its filter: until the file is made again, a
  lookup reads the shard, or its lines since the filter the file has for it.
- **A process went on with the epoch of a segment whose checkpoint had been made again** (in 4.0.0 too). A
  segment's checkpoint names the segment's epoch, which the segment's index files and the entries of the global
  indexes refer to. A checkpoint that was lost (it is a derived file), one that did not fit its data and was
  rebuilt, and every checkpoint `rebuildIndex()` made got a new epoch, and nothing told the other processes: a
  long-running one kept the key index it held, under the epoch that was gone. No answer was wrong for it. It read
  shards the global index could have ruled out, and the index files it then wrote named an epoch no other process
  had, which made those processes build the same files again. A new epoch of a segment that was there now comes
  under a new lock epoch, which makes every process read the database's files again (STORAGE_FORMAT.md §6.4).
- **`getMetrics()`, `explain()` and `backup()` could write index files** (in 4.0.0 too). They change nothing of a
  database. But when one of them met a checkpoint that did not fit its data file, it rebuilt the segment's indexes
  as a read does: the field and spatial index files of the segment were written again, and the checkpoint was not,
  so those files named an epoch no checkpoint had and the next process built them once more. They now replay the
  lines in memory, as for a checkpoint that is missing, and leave every file as it is; the next read or write that
  loads the segment rebuilds the checkpoint.
- **A refused write left the database marked for recovery.** In a sharded database a write that was refused after
  it had written records (an `update()` whose fifth record can't take the change, a later entry of a
  `bulkWrite()`) was undone, but the shards it had touched stayed noted in the state record: until the next read or
  write, which ran a recovery, `checkIntegrity()` answered `ok` false with `pendingRecovery`, and `getMetrics()`
  `recoveryPending`. A refused write leaves nothing behind now. A write that fails (an error of the disk) still
  leaves the recovery to the next session.
- **`setRules()` and `checkIntegrity()` could take minutes with a unique rule under a small cache limit.** The
  check that no two records hold one value compares the values a share at a time, a pass over the records for
  each share, so that the values held at once fit the limit. With a small `cacheMemoryLimit` a share was a fraction
  of one value: a database of 80 records was read twenty-five thousand times. A share is at least the values of
  one batch of records (10 000) now, which are decoded together whatever the limit is.
- **`compact()` wrote a line into a shard that had never held one** (a shard an insert had begun before it was
  undone): the tombstone of the last key of the shard before it. `checkIntegrity()` then reported a bad line, and
  every later `compact()` moved it to quarantine and wrote it again. No record was affected.
- **Removing the rules, or the last index, could report success when nothing was removed.** `setRules($db, [])`
  removes the rules file, and dropping the last field or spatial index removes the index list. When that file
  could not be removed the call answered as if it had worked: the process went on without the rules (or the
  index) while the file said otherwise to every other process. Both now throw a `RuntimeException`, and nothing
  changes.
- **A buffered insert could be lost after another process died in the middle of its own** (in 4.0.0 too). A process
  that had flushed its write buffer remembered that the buffer file was gone. When another process then buffered a
  record and was killed in the middle of the line, the first process appended its next record without looking at
  the file: the record ended on the torn line, and the flush set both aside as one damaged line. What a process
  remembers of the buffer's end now goes with everything else a write of another process makes stale: the torn
  line is set aside and cut first, and the record is kept.
- **A flush of the write buffer loaded the key index the process held** (in 4.0.0 too). The flush read the next key
  from the key index and left it out of the cache: the insert of the buffered records loaded it again from its
  checkpoint and the lines after it, and a flush that failed because the buffer could not be renamed left the
  process without it although nothing had been written. The index stays in the cache. A flush that failed after
  its rename had moved the buffer (the rename moved it and still reported a failure, or its sync failed in durable
  mode) was taken for a write that wrote nothing: the process kept what it remembered of the buffer, and other
  processes were not told to look again. It is a write that failed now: the process forgets what it holds of the
  database, the generation moves, and the flush reports `rolled_back`; the moved records are flushed by the next
  session, with their keys, as before. A flush that succeeds writes and syncs the lock file as before.
- **A long-running process that used many databases grew without bound** (in 4.0.0 too). What a process remembers
  of each database it has used (a few KiB) was not covered by `cacheMemoryLimit`: a worker that went through
  thousands of databases was over the limit for good, lost its cache with every operation, and ended at PHP's
  `memory_limit` (at 32M: after about 3500 small databases). Over the limit a process now forgets the databases it
  holds no index of, except the 64 it used last. The lines parsed after an index's checkpoint are dropped by the limit as
  the indexes are. A process also kept things of databases that had been dropped and of shards a compaction had
  removed; it keeps nothing of them now.
- **A restore that was refused or failed left a damaged database open to the process that tried** (in 4.0.0
  too). After `restore()` was refused, or failed, for a database that answers `FORMAT_DAMAGED`, the same process
  read records of an old generation of it, or nothing, and could write. The database stays damaged to that
  process as to every other.
- **`getMetrics()` of a sharded database whose `shards.json` can't be read said `records` 0.** The number comes
  from the shards then.
- **A state record with an empty token was accepted.** By STORAGE_FORMAT.md §4.2 it is damaged, and is read so.
- **`-0.0` and `0.0` were two values in a process with opcache** (in 4.0.0 too). The engine made them one by
  adding `0.0`, and opcache's optimizer takes that sum for the float itself. With opcache on (the usual setup of
  a web SAPI) `distinct()` and groups listed both zeros, and a find of `0.0` through a field index missed the
  record that holds `-0.0` (a scan found it). They are one value everywhere again, by a comparison. A field index
  written by a process with opcache may hold `-0.0` in a bucket of its own: `createFieldIndex()` on the field
  builds it again.
- **The first look at a database cost more the more databases a process knew** (in 4.0.0 too). A process that opens
  a database for the first time looked through everything it kept, of every database, for entries of that one to
  drop; there are none. A worker that went through 2000 small databases spent 3 to 4 seconds on that where 1 is
  the work (400 databases: 255 ms where 181 are). Nothing is searched at a first look now.
- **An instance with caches of its own, used inside an operation of another instance** (in 4.0.0 too). After
  `disableStaticCache()` every instance has its own caches. One that was used while another instance of the process
  held the database's lock (an error handler or a callback that reads the same database) answered from what it had
  read earlier: it missed records written since, and the instance that held the lock did not see a record the
  other one wrote. Both now compare what they hold with the state of the lock session.
- **A lookup threw when a lost global field index could not be written again** (in 4.0.0 too). In a sharded
  database whose `.gfx` was gone and whose directory took no new file (a full disk, a read-only directory), a
  `find()`, `update()` or `delete()` by the indexed field and the check of a unique rule on it threw
  `RuntimeException` ("failed to write index"). The lookup now reads the shards and their field indexes as it does
  without the file, with the same answer and the same unique check; the next session that can write makes the file
  again (STORAGE_FORMAT.md §6.5, DURABILITY.md §3: a derived file only costs a rebuild).
- **`deletedCount` after a rolled-back delete.** In a sharded database the counters of deleted records
  (`getShardInfo()['deletedCount']`, `compact()['freedSlots']`) stayed raised when a delete was rolled back.
  They are put back to what they were before the write.
- **Memory to load the library.** Without opcache, PHP compiled the 1.2 MB `noneDB.php` with its comments: loading
  peaked at 11.1 MiB over the start of the process (4.0.0: 8.8 MiB), and a small query (10 000 records in shards of
  100, a `find()` by a field and a `sum()`) needed a `memory_limit` of `14M`. The artifact now leaves out the
  comments of its internal classes (0.94 MB; each comment becomes its newlines, so line numbers stay): loading
  peaks at 10.6 MiB, about 0.5 MiB less, and keeps 0.2 MiB less of compiled code. **Give the library a
  `memory_limit` of at least `16M`** without opcache, the small query included (it fills 12 MiB of PHP's 2 MiB chunks,
  and some PHP builds hold more at their start); with opcache, the process that
  compiles the file needs `20M` (was `22M`). OPERATIONS.md §10. The public classes keep their doc comments; the
  test build and `src/` keep every comment, and `noneDB-migrate.php` is built the same way.
- **Deleting many records that share one value of an indexed field was slow** (in 4.0.0 too). An index that follows
  the data took each removed key out of its bucket's list by a search and a copy of the whole list, so k keys out of
  a bucket of n cost k × n: a delete of 10 000 of 60 000 records with one value took 6.3 s (4.0.0: 27–31 s on a
  busier machine), against 0.1 s when the values differ. Updates that move keys out of a bucket and a TTL purge of
  records that expire together paid the same. The replay now notes the keys that leave a bucket and takes them out of
  each list once when it ends (n + k): the same delete takes 0.1–0.5 s, no more than when the values differ in the
  same runs (`build/evidence/V4.1/bucket-delete/`). The index files are the same (ARCHITECTURE.md "Tails").
### Storage format and durability

- A switch to shards writes each shard's checkpoint with the counters of the shard's own lines (`n` was the shard
  size whatever the lines held; keys were never affected: the highest key is kept by its tombstone). A checkpoint
  4.0.0 wrote that way stays valid (STORAGE_FORMAT.md §6.4: a shard's `n` is at least what its lines say).
- A global spatial index (`.grx`) says with the header member `lv` 2 that its lock epoch vouches for its entries
  (§6.5). One without it, as 4.0.0 wrote them, is used entry by entry and written again once checked; 4.0.0 reads
  a file with `lv` as its own.
- STORAGE_FORMAT.md §5.1: the optional `rules` file (a sealed record, replaced atomically and synced in both
  modes) and the derived `ttl.next`; §6.5: the `v` of `.fx`/`.gfx` is 1 for a field name without `.`, 2 with one.
  `.rx`/`.grx` stay 1. A 4.0.0 database has neither file and opens unchanged.
- STORAGE_FORMAT.md §4.2.1, §7.4: the journal of a transaction lives in the database's `LOCK` file after the
  state record (a header at bytes 128–255, lines from 256), and a transaction over several databases commits by
  creating `.nonedb-maintenance/txn/{id}`. noneDB 4.0.0 reads the first 128 bytes of `LOCK` only and never
  truncates the file: what keeps it out of a pending database is the flag `m`, which it knows. No new file in a
  database directory, no new flag.
- DURABILITY.md §3.1: the sync order of a transaction (`2F + 1` syncs for one database, `N + 2F + 2` for several);
  §2 and §6: `pendingRecovery`; §5: `transaction()` and `bulkWrite()` are atomic under SIGKILL. An
  `update()`/`increment()` by filter, an upsert that matched several records and `purgeExpired()` outside a
  transaction may be applied in part after a SIGKILL (as any write of several records); a write of one record (an
  `increment()` of one record, an upsert that inserts, `findOneAndUpdate()`) is before or after. §6: the operation
  names `update`, `bulkWrite`, `findOneAndUpdate`, `findOneAndDelete`, `setRules`, `purgeExpired`, `transaction`.

### Known issues

- **A rollback still loads some indexes again.** After the undo of a write that wrote, the field and spatial indexes
  of the segments it appended to are loaded again at their next use, and so is the key index in the cases named in
  Fixes ("A rollback in the single layout cost more the larger the database"). In the sharded layout the undo still
  goes through the shard list once; a plain write (not a transaction or a `bulkWrite()`) that fails with an I/O error
  leaves its shards to the next session, which counts every shard again.

### Not in this release

- **Change streams**: they need a server that keeps running.
- **The aggregation pipeline language**: `aggregate()` covers the grouped aggregates.
- **Savepoints and nested transactions**, and transactions that span more than one store.
- **Paths in spatial fields.**

---

## v4.0.0 (2026-11-01)

### A new engine and a new storage format

noneDB 4 keeps what noneDB is: one PHP file, no server, no extension, plain JSON lines on disk. Underneath, the
engine is new. It has its own storage format (format 4) and opens a database only when it can prove what the
database is. Writes are rolled back when they fail, and crash recovery never loses a write it acknowledged. Durable
mode survives a power loss. Backups are consistent, metrics are cheap, and the costs of operations are bounded.

noneDB 4 does not read the files of noneDB 1.x–3.x, and has no compatibility layer for them. A separate tool,
`noneDB-migrate.php`, converts them once, verified and reversible ([docs/MIGRATION.md](docs/MIGRATION.md)).

Requirements: PHP 8.1 or later, 64-bit (tested on 8.1–8.5); the `json` extension, and `mbstring` for Unicode case
folding in `like()`.

What "production-ready" covers: embedded use on one machine with a local file system. It does not cover
multi-record ACID transactions, or network file systems (NFS, SMB, a volume shared by several containers).

---

### Upgrading from 1.x–3.x (read first)

1. **Migrate the databases.** Stop every process that uses the directory, then run the tool with the key the
   databases were written with:
   ```bash
   NONEDB_SECRET=... php noneDB-migrate.php --dir=./db --dry-run
   NONEDB_SECRET=... php noneDB-migrate.php --dir=./db --backup-dir=/var/backups/nonedb --confirm-stopped --verify
   ```
   The tool reads 1.4, 2.0–2.3, 3.0–3.2 and the unreleased 3.3 development state. Each version's records come
   through as that version returned them, with their keys. Records a version had deleted stay deleted, even where
   its data file still holds them. The old files are backed up first, then kept until `--cleanup`; `--restore`
   brings them back. A database whose files don't determine its records is reported and left alone: nothing is
   guessed.
2. **Until then the engine refuses the old files.** While `dbDir` holds files that are not noneDB 4 objects, no
   database is created and none is answered as missing (`UNSUPPORTED_FORMAT`). An old database never looks empty.
   noneDB 4 databases in the same directory keep working.
3. **PHP 8.1+.** PHP 7.4 and 8.0 are no longer supported.
4. **Removed methods:** `enableIndexing()`, `isIndexingEnabled()`, `flushSpatialIndexes()`, `clearDistanceCache()`,
   `clearCentroidCache()` and `noneDBQuery::compareValues()`. Index use follows `fieldIndexEnabled` and
   `spatialIndexEnabled`; spatial indexes are written by the operations themselves; there are no distance caches.
5. **Changed:**
   - `migrate()` is now `convertToSharded()`. It reports `"converted"` (else `"already_sharded"`,
     `"database_not_found"`, `"conversion_failed"`).
   - The `autoMigrate` setting is gone: `shardingEnabled` alone decides whether a database switches to shards
     by itself once it has assigned `shardSize` keys. Remove it from your `.nonedb` before you migrate: noneDB 4
     refuses settings it doesn't know (item 7), and so does the migration tool's pre-check, for a `.nonedb` the engine
     finds itself.
   - `migrateKey()` is a journaled store operation with its own rules (see "Keys" below). Its fourth argument
     takes options (`abort`).
6. **Error codes are new:** `RuntimeException` codes, with constants of `noneDB` (`LOCK_FAILED`,
   `UNSUPPORTED_FORMAT`, `FORMAT_DAMAGED`, `KEY_NOT_REGISTERED`, …; docs/API.md "Errors"). A failure after a
   commit point, or an undo that failed, is `OUTCOME_UNKNOWN` (3301).
7. **Settings are checked:**
   - A key that is not a setting is an `InvalidArgumentException`, in the array and in a `.nonedb` file. The
     message names it and suggests the setting it was probably meant to be, so a misspelled `durability` never
     means performance mode.
   - So is a setting given as `null`.
   - The options of a method are checked the same way: `createSpatialIndex()`, `withinDistance()`, `nearest()`,
     `restore()` and the key maintenance methods.
   - `durability`, `cacheMemoryLimit`, `filePermissions` and `directoryPermissions` are new.
   - Bool settings accept only `true/false`, `1/0` and `"1"/"0"/"true"/"false"`.
   - `lockTimeout` takes fractions of a second (docs/CONFIGURATION.md).
8. **Keys:** a store accepts only the keys registered for it. The first key creates the store; another key gets
   `KEY_NOT_REGISTERED` (never an empty database) until `registerKey()` adds it.

---

### Storage format 4 (docs/STORAGE_FORMAT.md, normative)

- **A store record** (`STORE`, `STORE.2`: two copies, a sequence number and a checksum) lists the keys that may open
  the directory.
- **One directory per database**, `{locator}.ndb4/`. The locator is an HMAC of the name under the key: a name
  can't be guessed without the key.
  - `FORMAT` is the database's identity: its `databaseId` (a UUID), its name and its shard size. It doesn't
    depend on the key.
  - `LOCK` holds the database lock and a 128-byte state record (generation, epoch, flags).
  - `CURRENT` names the active generation, `generations/N/`. Changing a database's layout, or restoring it, builds
    a new generation and publishes it by one atomic replacement of `CURRENT`.
- **Fail closed.** A database whose identity or active generation can't be proven fails with `FORMAT_DAMAGED`;
  nothing is guessed and nothing is removed. A file is repaired only with proof (the identity copy in the
  generation's metadata), and the repair is logged.
- **Data** stays JSON lines, with the key last in every line. Updates and deletes append; an unterminated last
  line is never a record. The next writer moves it to a verified quarantine file and cuts it.
- **Indexes are checkpoints of the data** and are rebuilt from it when they don't fit:
  - key indexes (`.kix`): 4 KiB blocks, each with its crc; dense or sparse;
  - field indexes (`.fx`): a static B+tree of ~4 KiB pages;
  - the global field index (`.gfx`) of a sharded database: one Bloom filter per shard, stored bit-sliced;
  - R-trees (`.rx`), and each shard's bounding box (`.grx`).

  A write appends to the data and leaves the index files alone. Checkpoints are written at the end of a session,
  past a threshold.

### Writes, durability and recovery (docs/DURABILITY.md)

- **Every write is one operation with one outcome:**
  - `committed`;
  - `rolled_back`: a failure before the commit point; every append of the operation is cut back;
  - `unknown`: a failure after the commit point, `OUTCOME_UNKNOWN`. The next access recovers.

  `getDurability()['lastOperation']` reports it.
- **`durability`:** `'performance'` (the default: what the operating system has accepted survives a crash of the
  process) or `'durable'` (Linux; every write is synced before it returns, so a power loss doesn't lose it).
  `'durable'` elsewhere is `UNSUPPORTED_DURABILITY` at construction. A sync that fails before the commit point is
  `DURABILITY_FAILED`, rolled back.
- **Locks:** a database lock across processes for every operation (shared to read, exclusive to write), and
  `lockTimeout` for every wait (`LOCK_FAILED`).
- **Crash recovery** applies complete lines and quarantines the rest; the recovery log (`getRecoveryLog()`) says
  what was done. A SIGKILL at any point of any operation leaves the state before or after it: tested at every
  step of every state machine (creation, drop, generation switch, compaction, key maintenance, migration, restore).
- **`checkIntegrity($db)`** reads every line and compares indexes and counters with the data. It writes nothing.

### Keys (STORAGE_FORMAT.md §9)

- `registerKey($dir, $registeredKey, $newKey)`: lets a second key open the store.
- `migrateKey($dir, $oldKey, $newKey)`: renames every database of the old key to its locator under the new one.
  - **Journaled, one commit point.** An interruption leaves the store closed (`MAINTENANCE_IN_PROGRESS`) until the
    same call runs again: before the commit it continues, or rolls back with `['abort' => true]`; after it, it
    only finishes.
  - **Busy:** a database in use makes it `MAINTENANCE_BUSY`, and nothing is written.
  - **No stale answers:** a process still running with the old key gets `MAINTENANCE_IN_PROGRESS` or
    `KEY_NOT_REGISTERED`, never an empty database.
- `repairStore($dir, $keys, $options)`: restores a store record whose two copies are both lost, from a saved
  `storeManifest` (complete) or, explicitly confirmed, from the keys given (`complete` false). One damaged copy is
  repaired automatically.

### Backup and restore (new, docs/BACKUP_RESTORE.md)

- **`backup($db, $dir)`:** one database at one moment, taken while it is in use. Its files are verified,
  `manifest.json` (SHA-256 of every file) is written last, and `store.json` is included. The directory is 0700,
  its files 0600.
- **`restore($dir, $db, $options)`:**
  - checks the backup completely, then publishes it as a new generation in one commit;
  - into the database it was taken from, into an absent one, or over a damaged one (whose generations are kept);
  - keys handed out after the backup are never handed out again;
  - another database's backup only with `force`.

### Monitoring (new, docs/OPERATIONS.md)

- **`getMetrics($db = null)`:** counters of the process and metadata of a database. Nothing is scanned or written.
  - the process: cache hits, misses and evictions, index reads, checkpoints, compactions, lock waits and
    timeouts, recovery events, durability, the last integrity check, memory;
  - a database: its identity, layout, counters and sizes by kind of file.

### Security

- **Permissions:** files `0640`, directories `0750` by default (`filePermissions`, `directoryPermissions`).
- **Paths:** `dbDir` is used by its canonical path, and a database directory that is a link is refused.
- **No secrets in logs:** recovery logs, metrics and error messages hold no key and no record value (tested).

### Queries (docs/QUERY.md)

- **A planner** reads only the candidates of each segment:
  - field index buckets and ranges, and key lookups;
  - it skips the shards the global indexes rule out;
  - it stops as soon as `first()`, `exists()` or `limit()` has enough;
  - top-k for `sort()` with a limit of up to 1000.

  `explain()` shows the plan without reading records. Every record read is still checked against every filter.
- **Sort order is total:** null < booleans < numbers < numeric strings < other strings < arrays; `min()`/`max()` use
  it too.
- **Semantics fixed since 3.2:**
  - `whereNot()` applies operators;
  - a `key` filter means the same in every clause;
  - NAN matches nothing;
  - `limit(0)` returns nothing;
  - aggregates ignore `select()`;
  - groups and `distinct()` use exact typed identity;
  - joins compare strictly and don't truncate floats;
  - `like()` and `search()` fold Unicode case;
  - a trailing `$` of a like pattern means "ends with".
- **Field indexes match by type**, as `find()` does: `1`, `1.0`, `"1"` and `true` are different values, and floats
  don't depend on `precision` or the locale.
- **Spatial fixes:**
  - polygons are closed (their east and north edges are included), and holes are respected;
  - MultiPolygon components are handled one by one;
  - malformed GeoJSON is invalid;
  - distances to edges are exact;
  - polygon validation is O(n log n), with exact orientation tests.

### Performance (docs/PERFORMANCE.md)

- Measured against the frozen 3.3 development state with the statistical performance gate (two independent runs,
  ABBA child processes). That state was itself measured against 3.2.0: single writes to 10,000 records 12–17 times
  faster, and no verified regression. The results and the known limits are in PERFORMANCE.md.
- **Bounded memory.** An operation holds the cache, its answer and one batch of the segment it works on, never the
  whole database or a whole segment. A segment is read 10,000 records at a time, so memory doesn't grow with
  `shardSize` or with a database that is not sharded (docs/CONFIGURATION.md). This holds for:
  - reads, aggregations and writes by filter;
  - field index builds and recovery;
  - `checkIntegrity()` and the switch to shards.

  `compact()` holds its segment's live bytes, and a spatial index build its entries. With shards of 100,000 records,
  a scan peaks at about 41 MiB and `checkIntegrity()` at 43 MiB (3.3-dev: 139 and 215 MiB). The migration tool
  converts 10 million records at PHP's default `memory_limit` of 128M.
- **10 million records** (1000 shards):
  - the first indexed query of a process takes 0.27 s (3.3-dev: 7.3 s);
  - a warm query takes 26 ms and its process peaks at 1.3 GiB (3.3-dev: 31 ms, 2.3 GiB);
  - queries work within a 512 MiB process (3.3-dev ran out of memory).
- **Data files in repeated use are held.** In a database of more than 16 segments, a process with a memory limit reads a
  data file whole once its use pays for it, and its records no longer cost an open and a read each. The bytes stay under
  half of the cache limit (docs/CONFIGURATION.md "The cache"), and they never change an answer.

### Code and tests

- **Modules:** `noneDB.php` is built from `src/` (one class per responsibility, `noneDB\Internal\…`), and
  `noneDB-migrate.php` from `migrate/`. `php tools/build.php --check` proves both artifacts are the build. Neither
  artifact contains test code: the test build adds fault points and counters.
- **Suites:** about 1950 tests (unit, integration, crash, concurrency, differential, migration), on PHP 8.1–8.5
  (8.3–8.5 and durable mode on Linux).
  - Expected values come from the specification or from the test's own models of the formats.
  - Mutation checks for every new mechanism.
  - Migration fixtures are written by the old releases themselves.
- **Documentation examples** run in CI against the built library (`tests/Docs/doctest.php`).

---

## v3.2.0 (2026-10-23)

### Reliability, security and correctness release

This release fixes every finding of a full code review. The IDs in parentheses (K-01, Y-14, ...) name
those findings; the tests in `tests/Regression` are annotated with the same IDs. Most changes are
internal; the few behaviour changes are listed under **Upgrade notes** below.

---

### Upgrade notes (read before upgrading)

1. **secretKey is validated.** An empty, missing, non-string or placeholder key
   (`CHANGE_THIS_TO_A_SECURE_RANDOM_STRING`, ...) now throws `InvalidArgumentException`.
   If your databases were created with the placeholder key, re-key them once:
   ```php
   noneDB::migrateKey('/path/to/db', 'CHANGE_THIS_TO_A_SECURE_RANDOM_STRING', bin2hex(random_bytes(32)));
   // then put the new key in .nonedb
   ```
2. **Database names are validated, not sanitized.** Only `A-Z a-z 0-9`, space, `'` and `-` are allowed.
   Other characters (`_`, `.`, `!`, non-ASCII, ...) throw `InvalidArgumentException` instead of being
   silently removed (`"my_db"` used to become `"mydb"`, and `"çalışan"` became `"alan"`, colliding with
   another database). Data written under the old, sanitized name is still there: use that name
   (e.g. `"mydb"`) or rename your code's names to valid ones.
3. **Relative `dbDir` in `.nonedb` is resolved against the `.nonedb` file** (`./db/` used to follow the
   running script, `db/` the working directory). Web pages and CLI/cron scripts therefore share one
   database directory. In a config array a relative `dbDir` follows the entry script. If an old
   directory exists and the new one doesn't, it keeps being used and an `E_USER_DEPRECATED` notice
   tells you to move it.
4. **A config array is merged over the `.nonedb` file** (as the documentation always said). Before, an
   array without `secretKey` silently ran with an empty key.
5. **The write buffer is off by default** (`bufferEnabled: false`). Direct writes are now faster and
   always visible to other processes. Buffers left by older versions are flushed automatically.
6. **Keys never change.** `compact()` keeps keys on sharded databases too (it used to renumber them),
   and drops shards that became empty.
7. **Reads never create anything.** `find()`, `count()`, `getDBs('name')`, `join()`, spatial queries...
   on a database that doesn't exist return an empty result (or `false` when `autoCreateDB` is off) and
   create no files. Only writes (`insert`, `createDB`, ...) create databases.
8. **Floats keep their type.** `2.0` is stored as `2.0` and read back as a float (it used to come back
   as the integer `2`). Already stored values are unchanged.
9. **`lockTimeout` is honoured.** Waiting longer than `lockTimeout` seconds for a database lock throws
   `RuntimeException` (it used to fall back to waiting forever). `0` waits forever.
10. **`noneDB.php` no longer sets `memory_limit` to `-1`** when it is included.
11. **Lock files carry state.** Each database has a `{db}.nonedb.lock` file holding a small state record
    (change counter, pending buffer, index journal). Don't delete lock files while processes use the
    database. Old-version leftovers (pre-3.2 buffer files, missing index list) are looked for once per
    database, not on every operation. Don't run 3.1 and 3.2 on the same database directory; if you go
    back to 3.1 and later return to 3.2, delete the `*.nonedb.lock` files first (with no process
    running) so that check runs again.

### Concurrency and durability

- **Database-level locking.** Every operation holds a lock on its database for its whole duration
  (shared for reads, exclusive for writes), across processes and instances. Concurrent inserts,
  updates and deletes no longer lose records or reuse keys (K-01).
- **Caches can't go stale.** A generation counter in the lock file's state record invalidates every
  cached index, meta and field/spatial index of a database as soon as another process writes it
  (K-07, Y-11, Y-13).
- **Atomic file writes.** Index, meta and other JSON files are written to a temp file and renamed;
  a crash can no longer leave a truncated index (Y-14). Unencodable data (invalid UTF-8, `NAN`, `INF`)
  is rejected before anything is written (K-03).
- **Self-healing indexes.** A missing, corrupt or out-of-date key index is rebuilt from the data file;
  deletions append a tombstone line so deleted records stay deleted after a rebuild. A torn last line
  (crash during an append) is cut off. Records are verified against their key when read.
- Lock file handles are opened close-on-exec: programs started by the process don't inherit them (an
  inherited copy would keep a lock held after the process died in the middle of a write).
- **Write journal.** Field indexes, spatial indexes and shard counters are rebuilt automatically if a
  writer dies half-way through an operation (the journal entry lives in the lock file's state record).
- **Idempotent buffer flush.** A crash during a buffer flush can no longer lose or duplicate records (K-08).
- Tested with real `SIGKILL` crashes and multi-process stress tests (`tests/Regression`).

### Performance

- **No per-operation checks for old versions.** The lock file is read on every lock acquisition anyway;
  its state record says whether the database was already checked for pre-3.2 leftovers, whether the
  write buffer holds records and whether the index journal has entries. Normal reads and writes
  therefore don't stat buffer files, glob for old files or re-derive the index list. Pre-3.0 data files
  are converted when their (missing) index is first needed.
- Lock file handles stay open between operations (one per database, at most 64; never shared with a
  forked child, never trusted after the file was replaced), and the change counter is written once per
  write session with a single fixed-size write.
- Loaded key indexes are trusted until another process writes the database (no `stat` per read).
- Query builder: `where()`/`orWhere()` filters are compiled once per query (operators validated,
  `$like`/`$regex` compiled), sort keys are computed once per record, and reading records in file order
  no longer sorts the offset map when it is already in order.
- `new noneDB()` no longer resolves the script directory unless a relative `dbDir` needs it, and a
  `dbDir` given in the config array skips resolving the file's one.
- Query sorting uses `array_multisort` on precomputed sort keys (same order as before, stable on every
  PHP version).
- `query()->nearest(k)` combined with other filters reads the nearest candidates in growing batches
  instead of putting every record in distance order (same results; it used to sort the whole database
  since k is applied after the other filters).

### Security

- `secretKey` is always honoured: the persistent hash cache is per key
  (`.nonedb_hash_cache_<fingerprint>`, mode 0600) and can no longer let a wrong key read data or
  "poison" the right key (S-01, S-02, S-03, S-14). The old `.nonedb_hash_cache` file is ignored
  (`migrateKey()` removes it).
- The key is never shown by `print_r`/`var_dump`/`var_export`, and instances can't be serialized (S-09).
- New database directories get an `.htaccess` (`Require all denied`) and an empty `index.html` (S-06).
- `noneDB::migrateKey($dir, $old, $new)` re-keys existing databases (also those from before 3.2, without
  leaving anything under the old key).
- A `secretKey` given in the config array is always validated as given: `null` is rejected also when
  there is no `.nonedb` file (it was reported as a missing config file) and in dev mode (it was silently
  replaced by the predictable dev mode key).
- Config values are validated (`shardSize`, `lockTimeout`, `lockRetryDelay`, `autoCompactThreshold`).

### Storage engine

- Pre-3.0 files are detected safely: a record whose first field is `data` is no longer mistaken for the
  old format and destroyed (K-02).
- Sharding: keys come from `meta.nextKey` and the shard size stored in each database's meta, so
  reopening with a different `shardSize` is safe (Y-10); migration never reuses keys (K-06); key lookups
  on sharded databases see new records (Y-09); empty shards are removed by `compact()`.
- Auto-compaction triggers when deleted/superseded records exceed the threshold relative to the file
  (not to the key counter) (O-22).
- Key filters accept integers and digit strings only (`'abc'`, `null`, `true`, `1.9` match nothing) and
  are combined (AND) with the other filters (Y-15, Y-16). `null` filters behave the same in `find`,
  `update` and `delete` (Y-17). Malformed `update()` input is rejected (Y-18).
- New `dropDB($name)`.

### Field and spatial indexes

- Indexed fields are recorded in `{db}.nonedb.indexes`; field names may contain any characters
  (`e-mail`, `şehir`, `first.name`) (Y-08). New shards, `null` values and type changes are indexed
  correctly (Y-12). Index files written by older versions are rebuilt on first use.
- Batch operations write each index file once (P-02).
- Spatial: indexes work on sharded databases (Y-02), cover new shards (Y-05) and survive migration
  (Y-04); buffered inserts are indexed (Y-01); the R-tree can no longer loop forever (Y-03).
- `nearest()` no longer cuts through a rounding tie at its search radius: a record just outside the
  radius whose distance rounds to the same value (and has the smaller key) was skipped although it sorts
  first.
- Spatial queries: correct results near the antimeridian and the poles (Y-06); `nearest()` with
  `maxDistance` returns the matches it finds (Y-07); `withinDistance()` measures to the nearest point of
  a geometry (a point inside a polygon is at distance 0); `withinPolygon()` accepts MultiPolygon and
  checks edges, not only vertices; queries without hits return immediately (O-24, O-34).
- GeoJSON validation rejects NaN/INF, strings as coordinates, self-intersecting rings and holes outside
  their shell; ring closure is compared numerically.

### Query builder

- `where()` calls are combined with AND (they used to overwrite the same field) (Y-21).
- `orWhere()` without `where()` returns only the records matching an OR group (it returned everything) (Y-20).
- Operators compare by type: numbers (and numeric strings) numerically, strings lexically; `null`,
  booleans and arrays never satisfy `$gt/$gte/$lt/$lte/between` (O-10). Unknown operators and invalid
  operands (`$in` without an array, a broken `$regex`) throw, whether or not there are records (O-11).
- `like()`, `$like` and `$regex` are safe: like patterns are literal except a leading `^` / trailing `$`;
  invalid regular expressions throw `InvalidArgumentException` (Y-19).
- `sort()` is a stable total order (missing/null first, then booleans, numbers, strings, arrays); several
  `sort()` calls sort by several fields (Y-22, O-12).
- `count()`, `withDistance()`, `nearest()`+`where()`, `groupBy()` key types, `search()` (Unicode,
  ignores `key`) fixed (O-01, O-04..O-08). `withDistance()` measures like `withinDistance()`/`nearest()`
  (0 inside a polygon, else to the nearest point of the geometry); it used the centroid, so a polygon
  could pass a 1 km filter and show a larger `_distance`.
- The direct `$db->between()` compares like `query()->between()` (it used PHP's loose comparison, so
  e.g. `true` was "between" 100 and 500).
- `removeFields()` removes fields from the stored records only; `select/except/join/withDistance`
  output never reaches storage (K-04, Y-26).
- `update()`, `delete()` and `removeFields()` run selection and write under one lock; the reads of one
  query (`get()`, `count()`, aggregates) run under one shared lock, so they see one state of the database.

### Other

- `getDBs()` lists each database once, includes sharded databases with their total size (O-03).
- `limit([])` and `sort([])` return `[]` (D-05). Typo "paramters" fixed (D-06).
- Removed dead code (legacy `.idx` key index, unused helpers); the query builder no longer uses Reflection.
- Examples use `examples/_bootstrap.php`, run from any directory and can be run repeatedly.
- Distance and centroid memo caches keep working when full (the older half is dropped) (D-08).
- Docs: `join()` example corrected (the record is attached under the foreign database's name), and the
  docs were checked against the code (return shapes, error messages, `whereNot()`/`notBetween()`
  semantics, spatial distance options).
- Benchmark scripts (`tests/*_benchmark.php`, `tests/sleekdb_comparison.php`) use their own temporary
  directory and key; `performance_benchmark.php` and `sleekdb_comparison.php` used to delete every file
  in the project's `db/` directory. Sizes can be passed on the command line (`php tests/performance_benchmark.php 100,1000`).
  New `tests/operation_benchmark.php` measures single-operation latency and can compare two versions;
  `docs/BENCHMARKS.md` was re-measured (3.2 vs 3.1 on the same machine).

### Test Results

- **PHP 8.5 compatible.** Tested on PHP 7.4, 8.2, 8.4 and 8.5 (Linux and macOS); CI runs 7.4 to 8.5.
  PHPUnit now fails on deprecations, so a new PHP version's deprecations show up in CI. The tests no
  longer call `Reflection*::setAccessible()` on PHP 8.1+ (deprecated in 8.5), tests that kill child
  processes don't go through a shell (with dash as `/bin/sh` the shell was killed and the child kept
  running), and the dev mode test runs in its own process (its constant leaked into later tests).
- **1084 tests** (about 19,000 assertions), new suite `tests/Regression` (Regression):
  one or more tests per review finding, multi-process tests, real `SIGKILL` crash tests, differential
  fuzzing against an independent model, lock-state tests.
- Expectations of existing tests changed only where a documented behaviour change requires it
  (database name validation, secretKey validation, `limit([])`/`sort([])`, `insert([])`, `orWhere()` and
  repeated `where()` semantics).

---


## v3.1.0 (2025-12-29)

### Major: Spatial Indexing + MongoDB-Style Comparison Operators

This release introduces **R-tree spatial indexing** for geospatial queries and **MongoDB-style comparison operators** for advanced filtering.

---

### Part 1: R-tree Spatial Indexing

#### GeoJSON Support

Full GeoJSON geometry support:
- **Point** - Single location `[lon, lat]`
- **LineString** - Path/route
- **Polygon** - Area with boundary (supports holes)
- **MultiPoint**, **MultiLineString**, **MultiPolygon**
- **GeometryCollection**

```php
// Insert GeoJSON data
$db->insert("restaurants", [
    'name' => 'Ottoman Kitchen',
    'location' => [
        'type' => 'Point',
        'coordinates' => [28.9784, 41.0082]  // [longitude, latitude]
    ]
]);
```

#### Spatial Index Management

```php
// Create R-tree index
$db->createSpatialIndex("restaurants", "location");
// Returns: ["success" => true, "indexed" => 150]

// Check if index exists
$db->hasSpatialIndex("restaurants", "location");  // true/false

// List all spatial indexes
$db->getSpatialIndexes("restaurants");  // ["location"]

// Drop index
$db->dropSpatialIndex("restaurants", "location");

// Rebuild index
$db->rebuildSpatialIndex("restaurants", "location");
```

#### Spatial Query Methods

All distance parameters and results are in **meters**.

```php
// Find within radius
$nearby = $db->withinDistance("restaurants", "location", 28.97, 41.00, 5000);  // 5000 meters

// Find in bounding box
$inArea = $db->withinBBox("restaurants", "location", 28.97, 41.00, 29.00, 41.03);

// Find K nearest
$closest = $db->nearest("restaurants", "location", 28.97, 41.00, 10);

// Find within polygon
$inPolygon = $db->withinPolygon("restaurants", "location", $polygon);
```

#### Query Builder Integration

```php
$results = $db->query("restaurants")
    ->withinDistance('location', 28.97, 41.00, 5000)  // 5000 meters
    ->where(['open_now' => true])
    ->withDistance('location', 28.97, 41.00)  // _distance field in meters
    ->sort('_distance', 'asc')
    ->limit(10)
    ->get();
```

#### Spatial Index File Structure

```
hash-dbname.nonedb.sidx.location      # R-tree spatial index
hash-dbname.nonedb.gsidx.location     # Global spatial index (sharded)
```

---

### Part 2: MongoDB-Style Comparison Operators

#### Operator Reference

| Operator | Description | Example |
|----------|-------------|---------|
| `$gt` | Greater than | `['age' => ['$gt' => 18]]` |
| `$gte` | Greater than or equal | `['price' => ['$gte' => 100]]` |
| `$lt` | Less than | `['stock' => ['$lt' => 10]]` |
| `$lte` | Less than or equal | `['rating' => ['$lte' => 5]]` |
| `$eq` | Equal (explicit) | `['status' => ['$eq' => 'active']]` |
| `$ne` | Not equal | `['role' => ['$ne' => 'guest']]` |
| `$in` | Value in array | `['category' => ['$in' => ['a', 'b']]]` |
| `$nin` | Value not in array | `['tag' => ['$nin' => ['spam']]]` |
| `$exists` | Field exists | `['email' => ['$exists' => true]]` |
| `$like` | Pattern match | `['name' => ['$like' => '^John']]` |
| `$regex` | Regular expression | `['email' => ['$regex' => '@gmail.com$']]` |
| `$contains` | Array/string contains | `['tags' => ['$contains' => 'featured']]` |

#### Usage Examples

```php
// Range query
$results = $db->query("products")
    ->where([
        'price' => ['$gte' => 100, '$lte' => 500],
        'stock' => ['$gt' => 0]
    ])
    ->get();

// Multiple operators
$results = $db->query("users")
    ->where([
        'role' => ['$in' => ['admin', 'moderator']],
        'status' => ['$ne' => 'banned'],
        'email' => ['$exists' => true]
    ])
    ->get();

// Combined with spatial queries
$results = $db->query("restaurants")
    ->withinDistance('location', 28.97, 41.00, 5000)  // 5000 meters
    ->where([
        'rating' => ['$gte' => 4.0],
        'cuisine' => ['$in' => ['turkish', 'italian']]
    ])
    ->get();
```

---

### Part 3: R-tree Performance Optimizations

| Optimization | Description |
|--------------|-------------|
| **Parent Pointer Map** | O(1) parent lookup instead of O(n) tree scan |
| **Linear Split Algorithm** | O(n) seed selection instead of O(n²) quadratic split |
| **Dirty Flag Pattern** | Single disk write per batch instead of n writes |
| **Distance Memoization** | Cached Haversine distance calculations |
| **Centroid Caching** | Cached geometry centroid calculations |
| **Node Size 32** | Fewer tree levels and splits (increased from 16) |
| **Adaptive nearest()** | Exponential radius expansion for efficient k-NN |

#### Performance Results

| Operation | 100 | 1K | 5K |
|-----------|-----|-----|-----|
| createSpatialIndex | 2.4 ms | 81 ms | 423 ms |
| withinDistance (10km) | 3 ms | 32 ms | 166 ms |
| withinBBox | 0.7 ms | 7 ms | 38 ms |
| nearest(10) | 2 ms | 2 ms | 2.4 ms |

#### Comparison Operator Performance

| Operator | 100 | 1K | 5K |
|----------|-----|-----|-----|
| `$gt`, `$gte`, `$lt`, `$lte` | 0.7 ms | 6-7 ms | 33-38 ms |
| `$in`, `$nin` | 0.7 ms | 6.5-7 ms | 36-37 ms |
| `$like`, `$regex` | 0.7 ms | 7 ms | 39 ms |
| Complex (4 operators) | 0.7 ms | 7.5 ms | 43 ms |

---

### New Methods

#### Spatial Index Methods (noneDB)
- `createSpatialIndex($dbname, $field)` - Create R-tree index
- `hasSpatialIndex($dbname, $field)` - Check if index exists
- `getSpatialIndexes($dbname)` - List all spatial indexes
- `dropSpatialIndex($dbname, $field)` - Remove index
- `rebuildSpatialIndex($dbname, $field)` - Rebuild index
- `withinDistance($dbname, $field, $lon, $lat, $meters)` - Find within radius (meters)
- `withinBBox($dbname, $field, $minLon, $minLat, $maxLon, $maxLat)` - Find in bbox
- `nearest($dbname, $field, $lon, $lat, $k)` - Find K nearest
- `withinPolygon($dbname, $field, $polygon)` - Find in polygon
- `validateGeoJSON($geometry)` - Validate GeoJSON

#### Query Builder Methods (noneDBQuery)
- `withinDistance($field, $lon, $lat, $meters)` - Spatial: within radius (meters)
- `withinBBox($field, $minLon, $minLat, $maxLon, $maxLat)` - Spatial: within bbox
- `nearest($field, $lon, $lat, $k)` - Spatial: K nearest
- `withinPolygon($field, $polygon)` - Spatial: within polygon
- `withDistance($field, $lon, $lat)` - Add `_distance` field to results (meters)

#### Comparison Operators in where()
- `$gt`, `$gte`, `$lt`, `$lte` - Numeric comparisons
- `$eq`, `$ne` - Equality comparisons
- `$in`, `$nin` - Array membership
- `$exists` - Field existence
- `$like` - Pattern matching (case-insensitive)
- `$regex` - Regular expression matching
- `$contains` - Array/string contains

---

### Test Results

- **970 tests, 3079 assertions** (all passing)
- 42 new comparison operator tests
- 24 new spatial + operator combination tests
- 48 new query documentation tests
- Full sharded spatial index support verified

### Documentation

New documentation files in `docs/`:
- `QUERY.md` - Complete query builder reference
- `SPATIAL.md` - Spatial indexing guide
- `CONFIGURATION.md` - Configuration options
- `API.md` - Complete API reference
- `BENCHMARKS.md` - Performance benchmarks

### Breaking Changes

None. Spatial indexing is a new feature in v3.1.0.

**Note:** All spatial distance parameters and results use **meters** as the unit:
- `withinDistance()` - distance parameter in meters
- `_distance` field in results is in meters
- `nearest()` `maxDistance` option is in meters

---

## v3.0.0 (2025-12-28)

### Major: Pure JSONL Storage Engine + Maximum Performance Optimizations

This release introduces a **pure JSONL storage format** with O(1) key-based lookups, plus PHP-only performance optimizations for maximum speed without requiring any extensions.

> **BREAKING CHANGE:** V2 format (`{"data": [...]}`) is no longer supported. Existing databases will be automatically migrated to JSONL format on first access.

---

### Part 1: JSONL Storage Engine

#### Storage Format Changes

```
Before v3 (V2 Format):
┌─────────────────────────────────────────┐
│ hash-dbname.nonedb                      │
│ {"data": [{"name":"John"}, null, ...]}  │
└─────────────────────────────────────────┘

After v3 (JSONL Format):
┌─────────────────────────────────────────┐
│ hash-dbname.nonedb                      │
│ {"key":0,"name":"John"}                 │
│ {"key":1,"name":"Jane"}                 │
│ ...                                     │
├─────────────────────────────────────────┤
│ hash-dbname.nonedb.jidx                 │
│ {"v":3,"n":2,"d":0,"o":{"0":[0,26],...}}│
└─────────────────────────────────────────┘
```

#### Index File Structure (.jidx)

```json
{
  "v": 3,
  "format": "jsonl",
  "created": 1735344000,
  "n": 100,
  "d": 5,
  "o": {
    "0": [0, 45],
    "1": [46, 52]
  }
}
```

| Field | Description |
|-------|-------------|
| `v` | Index version (3) |
| `format` | Storage format ("jsonl") |
| `created` | Creation timestamp |
| `n` | Next key counter |
| `d` | Dirty count (deleted records pending compaction) |
| `o` | Offset map: `{key: [byteOffset, length]}` |

#### Algorithmic Improvements

| Operation | V2 Format | V3 JSONL |
|-----------|-----------|----------|
| Find by key | O(n) scan | **O(1) lookup** |
| Insert | O(n) read+write | **O(1) append** |
| Update | O(n) read+write | **O(1) in-place** |
| Delete | O(n) read+write | **O(1) mark** |

#### Delete Behavior Change

**Before (V2):** Deleted records became `null` placeholders in the array, requiring `compact()` to reclaim space.

**After (V3):** Deleted records are immediately removed from the index. The record data remains in the file until auto-compaction triggers (when dirty > 30% of total records).

```php
// Old behavior (v2)
$db->delete("users", ["id" => 5]);
// Data: [rec0, rec1, null, rec3, ...]  // null placeholder

// New behavior (v3)
$db->delete("users", ["id" => 5]);
// Data file unchanged, index entry removed
// find() returns no result for deleted record
```

#### Auto-Compaction

JSONL format includes automatic compaction:
- Triggers when dirty records exceed 30% of total
- Rewrites file removing stale data
- Updates all byte offsets in index
- No manual intervention needed

```php
// Manual compaction still available
$result = $db->compact("users");
// ["ok" => true, "freedSlots" => 15, "totalRecords" => 100]
```

#### Sharding JSONL Support

Sharded databases now use JSONL format for each shard:
```
hash-dbname_s0.nonedb       # Shard 0 data (JSONL)
hash-dbname_s0.nonedb.jidx  # Shard 0 index
hash-dbname_s1.nonedb       # Shard 1 data (JSONL)
hash-dbname_s1.nonedb.jidx  # Shard 1 index
hash-dbname.nonedb.meta     # Shard metadata
```

---

### Part 2: Performance Optimizations

#### Static Cache Sharing

Multiple noneDB instances now share cache data via static properties:

```php
// Before: Each instance had separate cache
$db1 = new noneDB();
$db1->find("users", ['key' => 1]); // Loads index
$db2 = new noneDB();
$db2->find("users", ['key' => 1]); // Loads index AGAIN

// After: Instances share cache
$db1 = new noneDB();
$db1->find("users", ['key' => 1]); // Loads index, caches statically
$db2 = new noneDB();
$db2->find("users", ['key' => 1]); // Uses cached index - instant!
```

**New Static Cache Methods:**
```php
noneDB::clearStaticCache();      // Clear all static caches
noneDB::disableStaticCache();    // Disable static caching
noneDB::enableStaticCache();     // Re-enable static caching
```

**Improvement:** 80%+ faster for multi-instance scenarios

#### Batch File Read

Sequential disk reads are now batched with 64KB buffering:

```php
// Before: Each record = separate fseek + fread
// 1000 records = 1000 disk operations

// After: Sorted offsets + 64KB buffer
// 1000 records = ~16 disk operations (64KB chunks)
```

**Improvement:** 40-50% faster for bulk read operations

#### Single-Pass Filtering

Query builder now uses single-pass filtering instead of multiple `array_filter` calls:

```php
// Before: 8 separate array_filter passes
$results = array_filter($records, whereNot);
$results = array_filter($results, whereIn);
$results = array_filter($results, whereNotIn);
// ... 5 more passes

// After: Single loop with combined predicate
foreach ($records as $record) {
    if ($this->matchesAdvancedFilters($record)) {
        $filtered[] = $record;
    }
}
```

**Improvement:** 30% faster for complex queries

#### Early Exit Optimization

Queries with `limit()` (without `sort()`) now exit early:

```php
// Before: Always process ALL records
$db->query("users")->where(['active' => true])->limit(10)->get();
// Processes 100K records, returns 10

// After: Exit as soon as limit reached
$db->query("users")->where(['active' => true])->limit(10)->get();
// Processes until 10 matches found, exits early
```

**Improvement:** Variable, up to 90%+ faster for limit queries on large datasets

#### O(1) Count via Index Metadata

```php
// Before: count() loaded ALL records into memory
$db->count("users");  // 100K records = 536ms (full scan)

// After: count() uses index metadata directly
$db->count("users");  // 100K records = <1ms (O(1) lookup)
```

**How it works:**
- Non-sharded: `count(index['o'])` - offset map entry count
- Sharded: `meta['totalRecords']` - metadata value

**Improvement:** 100-330x faster for count operations

#### Hash Cache Persistence

PBKDF2 hash computations are now persisted to disk:

```php
// Before: Cold start = 10-50ms per database (1000 PBKDF2 iterations)
// After: Cold start = <1ms (loaded from .nonedb_hash_cache file)
```

**File:** `db/.nonedb_hash_cache` (JSON format)

#### atomicReadFast() for Index Reads

Optimized read path for index files:

```php
// Before: atomicRead() with clearstatcache() + retry loop
// After: atomicReadFast() - direct blocking lock, no retry overhead
```

**Improvement:** 2-5ms faster per index read

---

### Performance Results

| Operation | v2.x | v3.0 | Improvement |
|-----------|------|------|-------------|
| insert 50K | 1.3s | 704ms | **2x faster** |
| insert 100K | 2.8s | 1.6s | **1.8x faster** |
| find(all) 100K | 1.1s | 554ms | **2x faster** |
| find(filter) 100K | 854ms | 434ms | **2x faster** |
| update 100K | 1.1s | 367ms | **3x faster** |

### SleekDB Comparison (100K Records)

| Operation | noneDB | SleekDB | Winner |
|-----------|--------|---------|--------|
| Bulk Insert | 3.34s | 30.76s | **noneDB 9x** |
| Find All | 595ms | 39.03s | **noneDB 66x** |
| Find Filter | 524ms | 41.64s | **noneDB 79x** |
| Update | 1.53s | 61.27s | **noneDB 40x** |
| Delete | 1.75s | 40.01s | **noneDB 23x** |
| Complex Query | 591ms | 41.3s | **noneDB 70x** |
| Count | **<1ms** | 96ms | **noneDB 258x** |
| Find by Key (cold) | 561ms | <1ms | SleekDB |

> **Note:** noneDB now wins **7 out of 8** operations. Count uses O(1) index metadata lookup.

---

### Part 3: Configuration File System

#### External Config File (.nonedb)

Configuration is now stored in an external JSON file instead of hardcoded in `noneDB.php`:

```json
{
    "secretKey": "YOUR_SECURE_RANDOM_STRING",
    "dbDir": "./db/",
    "autoCreateDB": true,
    "shardingEnabled": true,
    "shardSize": 10000,
    "autoMigrate": true,
    "autoCompactThreshold": 0.3,
    "lockTimeout": 5,
    "lockRetryDelay": 10000
}
```

**Benefits:**
- Secrets stay out of source code
- Easier upgrades (just replace `noneDB.php`)
- Different configs for different environments
- `.nonedb` can be gitignored

#### Configuration Methods

```php
// Method 1: Config file (recommended)
// Place .nonedb in project root or parent directories
$db = new noneDB();

// Method 2: Programmatic config
$db = new noneDB([
    'secretKey' => 'your_key',
    'dbDir' => './db/'
]);

// Method 3: Dev mode (skips config requirement)
noneDB::setDevMode(true);
$db = new noneDB();
```

#### Dev Mode

For development without a config file:

```php
// Option 1: Environment variable
putenv('NONEDB_DEV_MODE=1');

// Option 2: Constant
define('NONEDB_DEV_MODE', true);

// Option 3: Static method
noneDB::setDevMode(true);
```

#### New Static Methods

```php
noneDB::configExists();       // Check if config file exists
noneDB::getConfigTemplate();  // Get config template array
noneDB::clearConfigCache();   // Clear cached config
noneDB::setDevMode(true);     // Enable dev mode
```

### Breaking Changes

1. **V2 format no longer supported** - Databases are auto-migrated on first access
2. **Delete no longer creates null placeholders** - Records removed from index immediately
3. **Index file (.jidx) required** - Each database/shard needs its index file
4. **compact() behavior changed** - Now rewrites JSONL file, not JSON array
5. **Config file or programmatic config required** - Use `.nonedb` file, constructor config array, or enable dev mode

### Migration

**Backwards Compatibility:** Databases created with any previous version (v1.x `{"data":[...]}` or v2.x JSON array format) are automatically migrated to the new JSONL format on first access. Your existing data is preserved - just upgrade and go.

**How it works:**
1. Old format detected (`{"data": [...]}` or JSON array)
2. Records converted to JSONL (one per line)
3. Byte-offset index created (`.jidx` file)
4. Original file overwritten with JSONL content

**No manual intervention required.**

### Test Results

- **774 tests, 2157 assertions** (all passing)
- Full sharding support verified
- Concurrency tests updated for JSONL behavior
- Count fast-path tests added
- Configuration system tests added (15 tests)

---

## v2.3.0 (2025-12-28)

### Major: Write Buffer System + Performance Caching + Index System

This release implements a **write buffer system** for dramatically faster insert operations on large non-sharded databases.

#### The Problem

Every insert previously required reading and writing the ENTIRE database file:
```
100K records (~10MB) → Each insert: Read 10MB → Decode → Append → Encode → Write 10MB
1000 inserts on 100K DB = ~500 seconds (8+ minutes!)
```

#### The Solution

```
┌─────────────────────────────────────────────────────────────────┐
│  Before v2.3: Full File Read/Write Per Insert                  │
├─────────────────────────────────────────────────────────────────┤
│  insert() → read entire DB → append 1 record → write entire DB │
│  Time per insert: O(n) where n = total records                 │
└─────────────────────────────────────────────────────────────────┘

┌─────────────────────────────────────────────────────────────────┐
│  After v2.3: Append-Only Buffer                                 │
├─────────────────────────────────────────────────────────────────┤
│  insert() → append to buffer file (no read!)                    │
│  When buffer full → flush to main DB                            │
│  Time per insert: O(1) constant time!                          │
└─────────────────────────────────────────────────────────────────┘
```

#### How It Works

1. **Inserts go to buffer file** (JSONL format - one JSON per line)
2. **No full-file read** required for each insert
3. **Auto-flush when:**
   - Buffer reaches 1MB size limit
   - 30 seconds pass since last flush
   - Graceful shutdown occurs
4. **Read operations flush first** (flush-before-read strategy)

#### Buffer File Format

```
hash-dbname.nonedb           # Main database
hash-dbname.nonedb.buffer    # Write buffer (JSONL)
```

For sharded databases, each shard has its own buffer:
```
hash-dbname_s0.nonedb.buffer  # Shard 0 buffer
hash-dbname_s1.nonedb.buffer  # Shard 1 buffer
```

#### Configuration

```php
private $bufferEnabled = true;           // Enable/disable buffering
private $bufferSizeLimit = 1048576;      // 1MB buffer size
private $bufferCountLimit = 10000;       // Max records per buffer
private $bufferFlushInterval = 30;       // Auto-flush every 30 seconds
private $bufferAutoFlushOnShutdown = true;
private $shardSize = 100000;             // 100K records per shard
```

#### New Public API

```php
// Manual flush
$db->flush("users");              // Flush specific database
$db->flushAllBuffers();           // Flush all databases

// Buffer info
$info = $db->getBufferInfo("users");
// ['enabled' => true, 'sizeLimit' => 1048576, 'buffers' => [...]]

// Configuration
$db->enableBuffering(true);       // Enable/disable
$db->setBufferSizeLimit(1048576); // Set to 1MB
$db->setBufferFlushInterval(60);  // Set to 60 seconds
$db->setBufferCountLimit(5000);   // Set to 5000 records
$db->isBufferingEnabled();        // Check if enabled
```

---

### Performance Caching System

#### Hash Caching
PBKDF2 hash computation is now cached per instance:
```php
// Before: 1000 iterations per call (~0.5-1ms each)
// After: Computed once, cached for subsequent calls
```

#### Meta Caching with TTL
Metadata is cached with a 1-second TTL to reduce file reads:
```php
$meta = $this->getCachedMeta($dbname);  // Uses cache if valid
```

---

### Primary Key Index System

New index file provides O(1) key existence checks:
```
hash-dbname.nonedb.idx
```

```json
{
    "version": 1,
    "totalRecords": 100000,
    "sharded": true,
    "entries": {
        "0": [0, 0],
        "10000": [1, 0]
    }
}
```

#### Index Public API

```php
$db->enableIndexing(true);        // Enable/disable indexing
$db->isIndexingEnabled();         // Check if enabled
$db->rebuildIndex("users");       // Rebuild index for database
$db->getIndexInfo("users");       // Get index statistics
```

#### How Index Works

1. **Auto-build**: Index is built on first key-based lookup
2. **Auto-update**: Index updated on insert/delete operations
3. **Auto-rebuild**: Index rebuilt after compact() operation
4. **Graceful fallback**: If index is corrupted, falls back to full scan

#### Breaking Changes

None. All existing APIs work without modification.

---

## v2.2.0 (2025-12-27)

### Major: Atomic File Locking

This release implements **professional-grade atomic file locking** to ensure thread-safe concurrent access. No more lost updates or race conditions!

#### New Core Methods

Three new private methods handle all file operations atomically:

```php
// Atomic read with shared lock (LOCK_SH)
private function atomicRead($path, $default = null)

// Atomic write with exclusive lock (LOCK_EX)
private function atomicWrite($path, $data, $prettyPrint = false)

// Atomic read-modify-write in single locked operation
private function atomicModify($path, callable $modifier, $default = null)
```

#### How It Works

```
┌───────────────────────────────────────────────────────────┐
│  Before v2.2 (Race Condition)                             │
├───────────────────────────────────────────────────────────┤
│  Process A: read → modify → write                         │
│  Process B:    read → modify → write                      │
│  Result: Process A's changes LOST!                        │
└───────────────────────────────────────────────────────────┘

┌───────────────────────────────────────────────────────────┐
│  After v2.2 (Atomic Operations)                           │
├───────────────────────────────────────────────────────────┤
│  Process A: [LOCK → read → modify → write → UNLOCK]       │
│  Process B:        [wait...] [LOCK → read → modify → ...]│
│  Result: ALL changes preserved!                           │
└───────────────────────────────────────────────────────────┘
```

#### Test Results

| Scenario | Before v2.2 | After v2.2 |
|----------|-------------|------------|
| 2 processes × 100 inserts | 46-199 records (up to 77% loss) | **200/200** (0% loss) |
| 5 processes × 50 inserts | 41 records (83.6% loss!) | **250/250** (0% loss) |

#### Updated Methods

All write operations now use atomic locking:
- `insert()`, `update()`, `delete()`
- `insertSharded()`, `updateSharded()`, `deleteSharded()`
- `readMeta()`, `writeMeta()`, `getShardData()`, `writeShardData()`

#### Configuration

New configuration options for fine-tuning:

```php
private $lockTimeout = 5;        // Max seconds to wait for lock
private $lockRetryDelay = 10000; // Microseconds between retry attempts
```

### Performance Benchmarks Updated

Added 500K record benchmarks. Key highlights:
- `find(key)` stays at **23ms** even at 500K records (thanks to sharding)
- Full table operations scale linearly (~3-5s for 500K records)

---

## v2.1.0 (2025-12-27)

### New Features

#### Advanced Filter Methods

New chainable filter methods added:

```php
// OR condition
$db->query("users")
    ->where(["department" => "IT"])
    ->orWhere(["department" => "Engineering"])
    ->orWhere(["role" => "admin"])
    ->get();

// Array membership
$db->query("users")
    ->whereIn("status", ["active", "pending"])
    ->whereNotIn("role", ["banned", "suspended"])
    ->get();

// Negation filters
$db->query("users")
    ->whereNot(["deleted" => true])
    ->notLike("email", "test")
    ->notBetween("age", 0, 18)
    ->get();
```

**New Methods:**
- `orWhere($filters)` - OR condition filtering
- `whereIn($field, $values)` - Value in array
- `whereNotIn($field, $values)` - Value not in array
- `whereNot($filters)` - Not equal filter
- `notLike($field, $pattern)` - Pattern should not match
- `notBetween($field, $min, $max)` - Value outside range

#### Full-Text Search

Multi-field search support:

```php
$results = $db->query("products")
    ->search("wireless keyboard")
    ->get();

// Search in specific fields
$results = $db->query("users")
    ->search("john", ["name", "email", "bio"])
    ->get();
```

#### Database Joins

Cross-database join support:

```php
$orders = $db->query("orders")
    ->where(["status" => "completed"])
    ->join("users", "user_id", "id")
    ->get();
// Each order now includes related user data
```

#### Grouping & Aggregation

GROUP BY and HAVING support:

```php
$categories = $db->query("products")
    ->groupBy("category")
    ->having("count", ">", 10)
    ->having("avg:price", ">", 100)
    ->get();
```

**Having aggregate types:**
- `count` - Group count
- `sum:field` - Field sum
- `avg:field` - Field average
- `min:field` - Minimum value
- `max:field` - Maximum value

#### Field Projection

Select or exclude fields from results:

```php
// Get only specific fields
$users = $db->query("users")
    ->select(["name", "email", "avatar"])
    ->get();

// Exclude sensitive fields
$users = $db->query("users")
    ->except(["password", "token", "secret_key"])
    ->get();
```

#### removeFields() Terminal Method

Permanently remove fields from matching records:

```php
$result = $db->query("users")
    ->where(["status" => "deleted"])
    ->removeFields(["personal_data", "payment_info"]);
// ["n" => 5, "fields_removed" => ["personal_data", "payment_info"]]
```

**Features:**
- Works with sharded databases
- `key` field is protected (cannot be removed)
- Can be combined with all filter methods

#### Method Aliases

Convenience aliases:

```php
->skip(20)      // Same as offset(20)
->orderBy("name", "asc")  // Same as sort("name", "asc")
```

### Bug Fixes

- **whereIn/whereNotIn null handling**: Fixed null value filtering by using `array_key_exists()` instead of `isset()`
- **join() array/object key handling**: Fixed crash when local or foreign key values are arrays or objects - now gracefully returns null for non-scalar keys

### Improvements

#### Test Suite
- **723 tests, 1916 assertions** (v2.0: 448 tests, 1005 assertions)
- +275 new tests added
- `NewChainingMethodsTest.php` - 100 tests (new methods)
- `NewMethodsEdgeCasesTest.php` - 50 tests (edge cases)
- `NewMethodsShardedTest.php` - 18 tests (sharded DB support)
- `RemoveFieldsTest.php` - 29 tests (removeFields)
- `TypeEdgeCasesTest.php` - 79 tests (type validation & edge cases)

#### Documentation
- `README.md` - All new methods documented
- Method Chaining section organized into 5 categories
- 15+ new code examples added

### Breaking Changes

None. All v2.0.x APIs remain backward compatible.

### Migration Guide

> **CRITICAL:** Before updating, backup your `$secretKey` from the old `noneDB.php`. Restore it after update or you'll lose access to your data!

To upgrade from v2.0.x to v2.1.0:
1. **Backup** your `$secretKey` from current `noneDB.php`
2. Update `noneDB.php` file
3. **Restore** your `$secretKey` in the new file
4. Start using new features (optional)

---

## v2.0.0 (2025-12-27)

### New Features

#### Method Chaining (Fluent Interface)
Query builder pattern with method chaining support.

```php
// Old API (still works)
$results = $db->find("users", ["active" => true]);
$sorted = $db->sort($results, "score", "desc");
$limited = $db->limit($sorted, 10);

// New Fluent API
$results = $db->query("users")
    ->where(["active" => true])
    ->sort("score", "desc")
    ->limit(10)
    ->get();
```

**New noneDBQuery Class:**
- `query($dbname)` - Starts query builder
- Chainable methods: `where()`, `like()`, `between()`, `sort()`, `limit()`, `offset()`
- Terminal methods: `get()`, `first()`, `last()`, `count()`, `exists()`
- Aggregation: `sum()`, `avg()`, `min()`, `max()`, `distinct()`
- Write: `update()`, `delete()`

#### Auto-Sharding
Automatic sharding support for large databases.

```php
// Sharding is auto-enabled (after 10K records)
$db->isShardingEnabled();  // true
$db->getShardSize();       // 10000

// Shard info
$info = $db->getShardInfo("users");
// ["sharded" => true, "shards" => 5, "totalRecords" => 50000]

// Manual operations
$db->migrate("users");     // Migrate to sharded format
$db->compact("users");     // Clean up deleted records
```

### Bug Fixes

- **like() array handling**: `like()` function no longer crashes on array/object field values, safely skips them

### Improvements

#### Test Suite
- **448 tests, 1005 assertions** (v1.4: 0 tests)
- Unit, Feature, Integration test suites
- 67 edge case tests
- 40 chaining tests
- 28 sharding tests

#### Examples
11 example files rewritten/added:
- `basic-usage.php` - Basic CRUD operations
- `filtering.php` - Filtering and search
- `chaining.php` - Method chaining examples
- `aggregation.php` - Aggregation functions
- `query-methods.php` - Query methods
- `utility-methods.php` - Utility functions
- `sharding.php` - Sharding examples
- `database-management.php` - DB management
- `data-types.php` - Data types
- `real-world.php` - Real world scenarios
- `performance.php` - Performance tests

#### Documentation
- `README.md` - Comprehensive documentation

### Breaking Changes

None. All v1.x APIs remain backward compatible.

### Migration Guide

> **CRITICAL:** Before updating, backup your `$secretKey` from the old `noneDB.php`. Restore it after update or you'll lose access to your data!

To upgrade from v1.x to v2.0:
1. **Backup** your `$secretKey` from current `noneDB.php`
2. Update `noneDB.php` file
3. **Restore** your `$secretKey` in the new file
4. Start using new features (optional)

---

## v1.4.0 (2025-12-27)

- Initial release with core CRUD operations
- JSON-based file storage
- PBKDF2-hashed filenames
- Basic query methods (find, like, between, distinct)
- Aggregation functions (sum, avg, min, max, count)
- Utility methods (first, last, exists, sort, limit)

## v1.3.0

- Database management improvements

## v1.2.0

- Performance optimizations

## v1.1.0

- Bug fixes

## v1.0.0

- Initial release
