# noneDB 4 Operations

**Engine:** noneDB 4.1.0

This document is for the people who run noneDB in production: what to monitor, how to back up and restore,
how to rotate keys, and what to do when the engine refuses to work. File formats are in
[STORAGE_FORMAT.md](STORAGE_FORMAT.md), outcomes of writes in [DURABILITY.md](DURABILITY.md).

---

## 1. Metrics: `getMetrics(?string $dbname = null)`

`getMetrics()` returns cheap counters of the process and, for a database, its metadata. Nothing is scanned
and nothing is written: the buffer is not flushed, no recovery runs, no checkpoint is written. A full check
of the data is `checkIntegrity()` (§2).

```php
$db = new noneDB();
$db->insert("users", [["name" => "John"], ["name" => "Jane"]]);
$metrics = $db->getMetrics();         // ['process' => [...]]
$metrics = $db->getMetrics("users");  // ['process' => [...], 'database' => [...]]
```

### 1.1 `process`

Counters of the PHP process since it started, for every instance and database it used. They last one request
under a web server (PHP frees them with the request); a long-running CLI process keeps adding to them.

| Key | Meaning |
|---|---|
| `indexCache.hits` | An operation needed an index of a segment (key index, field index, R-tree) or a global index, and the process had it in memory. |
| `indexCache.misses` | It had to read it from disk: the whole file, or the header and first page of a paged field index. |
| `indexCache.evictions` | Cached indexes, parsed lines and data bytes the process dropped to stay under `cacheMemoryLimit` (CONFIGURATION.md). |
| `indexCache.limit` | The cache limit in bytes; 0: none. |
| `indexReads.pages` | 4 KiB pages read from index files: key-index checkpoints, field and global field indexes, R-trees (a whole file counts its pages). |
| `indexReads.bytes` | Bytes read from index files. |
| `checkpoints.written` | Derived files written: key-index checkpoints, field, global and spatial index files. |
| `checkpoints.seconds` | Time spent writing them. |
| `compactions.count` | Segments compacted (each data file replaced, STORAGE_FORMAT.md §6.2). |
| `compactions.seconds` | Time spent compacting them. |
| `locks.acquired` | Locks taken: database locks and `STORE.LOCK`. |
| `locks.waited` | Of these, the ones that had to wait for another process. |
| `locks.waitSeconds` | Time spent waiting. |
| `locks.timeouts` | Waits that ended with `LOCK_FAILED` after `lockTimeout`. |
| `recovery.events` | Events the process logged: a database's recovery log (STORAGE_FORMAT.md §7.1) and the store log (§3). |
| `recovery.actions` | The same, by `action` (for example `cut-tail`, `generation-recovered`, `restore`). |
| `durability` | `mode`, `lastOperation`, `lastSyncError` and `syncs`, as `getDurability()` (DURABILITY.md §6). |
| `integrity` | The last `checkIntegrity()` of the process: `database`, `ok`, `time`, `records`, `issues` (bad lines, torn tails and index mismatches together; `ok` is also false for a recovery that is due and for rules that don't hold, which `issues` doesn't count); `null` before the first. |
| `memory.usage`, `memory.peak` | `memory_get_usage()` and `memory_get_peak_usage()`. |

### 1.2 `database`

Read under the database's shared lock, from its files' metadata: the counters noneDB keeps, and one listing
of its directory for the sizes. A database that does not exist gives `['name' => ..., 'exists' => false]`,
and nothing is created.

| Key | Meaning |
|---|---|
| `name`, `exists` | |
| `databaseId`, `generation`, `layout`, `shardSize` | From FORMAT, CURRENT and the generation's metadata. |
| `segments` | Data files: 1 in the single layout, the shards in the sharded one. |
| `records`, `nextKey` | Live records and the next key of the data files (`getShardInfo()` flushes the buffer first, `getMetrics()` does not: see `bufferedRecords`). |
| `bufferedRecords` | Records in the write buffer, not yet in the data files. |
| `fieldIndexes`, `spatialIndexes` | The indexed fields. |
| `rules` | The rules file (§8): `none`, `valid`, `invalid` (damaged: writes stop) or `unsupported` (of a newer version). |
| `bytes` | Sizes of the database directory's files: `data` (segment data files), `indexes` (checkpoints and index files), `buffer`, `metadata` (FORMAT, CURRENT, LOCK, metadata, shards.json, indexes.json, rules, ttl.next), `recovery` (log and quarantine), `other` (anything else: an unreferenced generation, a set-aside shard file, a temp file), `total`. |
| `state.buffered` | The state record says the buffer may hold records (`b`). |
| `state.recoveryPending` | A crashed writer left work for the next one (`j`, `J`, `c`, `d`), or a process was killed inside a transaction (§9). |
| `integrity` | The last `checkIntegrity()` of this database in this process, as in §1.1; `null` before the first. |

What `checkIntegrity()` can't read, `getMetrics()` can't either: a damaged database (the next read or write
repairs what it can prove), or one whose generation switch was interrupted and waits for the next read or write to
recover it, is `FORMAT_DAMAGED`; one under maintenance `MAINTENANCE_IN_PROGRESS`. A database a killed transaction
left pending is read as it is (`state.recoveryPending` true, §9): its numbers include what the next session will
take back.

```php
$process = $db->getMetrics()['process'];
$database = $db->getMetrics("users")['database'];
$hitRate = $process['indexCache']['hits'] / max(1, $process['indexCache']['hits'] + $process['indexCache']['misses']);
```

**What to watch:**
- `indexCache.evictions` and `misses` growing with every operation of a long-running process: the cache limit
  is too small for the working set (CONFIGURATION.md "The cache").
- `locks.waited` / `locks.timeouts`: writers waiting for each other, or for a backup (with `writerPriority`, a wait for a
  database's turnstile counts too).
- `recovery.events`: above 0 a crash was recovered, damage was found, or a restore or a shard list rebuild ran;
  `recovery.actions` says which, `getRecoveryLog()` the details.
- `durability.lastSyncError` (durable mode): the disk reported an error.
- `database.bytes.other` above 0: leftovers (§6). `database.bytes.recovery`: quarantine files (§6).
- `database.state.recoveryPending`: a writer died; the next read or write recovers.
- `recovery.actions`: `transaction-rolled-back` counts the transactions of killed processes that were undone,
  `transaction-abandoned` the ones noneDB 4.0.0's key maintenance left open (§9).

## 2. Integrity checks and the recovery log

`checkIntegrity($db)` reads every line of a database and compares its indexes and counters with the data; it
writes nothing. Run it after an unclean shutdown, after restoring files by other means, and from time to time
(it reads the whole database: run it when the load is low). `getRecoveryLog($db)` lists what recovery did
(API.md "getRecoveryLog()").

```php
$report = $db->checkIntegrity("users");
if (!$report['ok']) {
    // badLines, tornTail, indexMismatches, pendingRecovery, transaction, rules say what
}
$events = $db->getRecoveryLog("users", 20);
```

| Finding | What it is | What to do |
|---|---|---|
| `tornTail` | An append that a crash cut | Nothing: the next write moves it to quarantine and cuts it |
| `badLines` | Lines that don't decode (damage) | Restore from a backup, or `compact()` (moves them to quarantine) |
| `indexMismatches` (key, field, spatial, global field, global spatial, meta) | An index or the counters disagree with the data; a global index would hide records of a shard from lookups | `rebuildIndex()`: it makes the key indexes again, the field and spatial indexes of every segment and the global ones, and recounts the shard counters |
| `indexMismatches` (`generation`) | A generation other than the active one (§6) | Inspect and remove it (§6) |
| `pendingRecovery` | A crashed writer's journal, an interrupted creation or drop | Any read or write recovers it |
| `transaction` with `state` `pending` (`pendingRecovery` true) | A process was killed inside a `transaction()` or a `bulkWrite()` | Any read or write undoes it, or completes it when it was committed (§9) |
| `transaction` with `state` `abandoned` | noneDB 4.0.0's key maintenance ran over a pending transaction: what the transaction had written is in the database for good | Check the records it wrote by hand (§9); the next transaction, `bulkWrite()` or key maintenance of 4.1 closes it and logs `transaction-abandoned` |
| `rules.violations` (`rules.ok` and the top-level `ok` false) | Records that break the database's rules: written behind their back (by noneDB 4.0.0, or into the files by hand), one entry per rule with its first message, a count and up to 10 keys | Change or delete those records (the writes check the rules again), or change the rules |
| `rules.file` `invalid` / `unsupported` (`rules.ok` and the top-level `ok` false) | The rules file is damaged, or of a newer version: writes stop (`FORMAT_DAMAGED` / `UNSUPPORTED_FORMAT`), reads go on | `setRules()` writes it again (§8), or `restore()` a backup |

A field index or an R-tree that fits its segment is compared with the records through its own format, with the data lines
after it replayed; one whose pages can't be read counts as a mismatch. One of another epoch is not compared: its next use
rebuilds it. A global field or spatial index is checked too: an entry a lookup would use must not rule its shard out for a
value or a geometry one of the shard's records holds (`global field F`, `global spatial F`).

## 3. Backups

[BACKUP_RESTORE.md](BACKUP_RESTORE.md): online backups of one moment, checks, restores, the store record.

## 4. Keys

A store lists the keys that may open it (STORAGE_FORMAT.md §3.1). Key operations are static methods that take
the store's directory; each returns `storeManifest`, the complete store record: keep the newest one somewhere
safe, `repairStore()` restores it.

<!-- doctest: skip -->
```php
// A second application with a key of its own
$r = noneDB::registerKey('/var/lib/app/nonedb', $key, $otherKey);

// Rotating a key: stop the application processes first
$r = noneDB::migrateKey('/var/lib/app/nonedb', $oldKey, $newKey);
if (!$r['success']) {
    // $r['code']: MAINTENANCE_BUSY (a database is in use: nothing was written), MAINTENANCE_IN_PROGRESS
    // (interrupted after its commit: run it again), FORMAT_DAMAGED (a directory didn't verify: rolled back)
}
file_put_contents('/secure/place/store-manifest.json', json_encode($r['storeManifest']) . "\n");
```

**Rotating a key:**
1. Stop the processes that use the store (a database in use makes the rotation `MAINTENANCE_BUSY`, and nothing
   is written).
   On Windows a process that has used a database keeps its `LOCK` open while it runs, and a directory with an open file
   in it can't be renamed. The rotation then stops with "run migrateKey() again": the store stays closed, nothing is lost,
   and a new run finishes it once that process has ended.
2. Run `migrateKey()`. Every database directory of the old key is renamed to the new key's locator; contents
   don't change. A process that still runs with the old key gets `MAINTENANCE_IN_PROGRESS` during the rotation and
   `KEY_NOT_REGISTERED` after it, never an empty database.
3. Put the new key in the configuration; restart long-running processes (FPM workers).
4. Keep the returned `storeManifest`.

An interrupted rotation leaves the store closed (`MAINTENANCE_IN_PROGRESS` for every process) until it is run
again with the same keys: before its commit it continues, or `['abort' => true]` undoes it; after the commit it
only finishes.

**A store whose record is lost** (both copies damaged, `FORMAT_DAMAGED` naming the store record):
`repairStore($dir, $keys, ['manifest' => $storeManifestOrStoreJson])` restores it completely. Without a manifest,
`['confirmManualRebuild' => true]` rebuilds it from the keys given (`complete` false: keys registered before
that have no database are lost). Every database directory must belong to one of the keys, else nothing changes.
One damaged copy is repaired automatically and logged in `.nonedb-maintenance/log.jsonl`.

## 5. When noneDB refuses to work

noneDB fails closed: when it can't prove a state, it stops with a code instead of guessing. The data files are
kept in every case.

| Code | Meaning | What to do |
|---|---|---|
| `UNSUPPORTED_FORMAT` | `dbDir` holds files that are not noneDB 4 objects: databases of noneDB 1.x–3.x, other files, a database directory that is a link. Existing databases keep working; no database is created or answered as missing | Migrate old databases (MIGRATION.md); move other files out; replace a linked database directory by the directory itself |
| `KEY_NOT_REGISTERED` | The configured key is not registered for the store | Use the registered key, or `registerKey()` |
| `MAINTENANCE_IN_PROGRESS` | A key operation or a migration is running or was interrupted (the journal `.nonedb-maintenance/journal.json` exists), or a database is marked by one | Wait, or run the interrupted operation again with the same arguments |
| `MAINTENANCE_BUSY` | A key operation found a database in use or the store locked (a backup or a transaction holds it shared), the new key already has a database of that name (the message names it), or a database has a transaction that could not be undone or completed (`checkIntegrity()` says more; §9). Nothing was written | Stop the processes, wait for the backup, run it again; for the other two causes see the message |
| `LOCK_FAILED` | A lock wasn't taken within `lockTimeout`: a long holder, or readers that never stop in front of a writer (no queue unless `writerPriority`) | A larger `lockTimeout`, find the long holder (`getMetrics()`: `locks`), retry the write; `writerPriority` (CONFIGURATION.md) when readers keep writers out |
| `OUTCOME_UNKNOWN` | A failure after a commit point, or an undo that failed | Read the state again before retrying; the next access recovers |
| `DURABILITY_FAILED` | A required sync failed (durable mode); rolled back | Check the disk (`getDurability()['lastSyncError']`) |
| `FORMAT_DAMAGED` | See below | See below |

**`FORMAT_DAMAGED`** names what can't be proven:
- **The store record** (both `STORE` copies invalid, or the two differ): §4, `repairStore()`.
- **A database's `CURRENT`** is invalid, or an interrupted generation switch left a `CURRENT` that names neither of
  its two generations: noneDB can't tell which generation was committed, so it removes neither.
  - **The way out:** `restore()` from a backup (BACKUP_RESTORE.md §4, "Over a damaged database"). The damaged
    generations stay in the directory for inspection.
  - **Without a backup, by hand** (with every process stopped):
    1. Copy the whole database directory `{dbDir}/{locator}.ndb4/` away first.
    2. In `generations/`, each numbered directory is a complete generation. Its `metadata` names its number, and
       `segments/` holds its data (JSON lines). Pick the generation to keep: usually the higher number, the
       switch's target; check its data files are complete (every line ends with a newline).
    3. Write `CURRENT` for it: the single line
       `{"magic":"NONEDB4","kind":"current","databaseId":"<FORMAT's databaseId>","generation":<N>,"checksum":"<sha256>"}`
       where the checksum is the SHA-256 of the line without its `,"checksum":...` member, followed by `}` and a
       newline (STORAGE_FORMAT.md §2, §4.3).
    4. Replace the state record of `LOCK` (its first 128 bytes; don't delete the file) with `1:`, 8 new
       lowercase hex digits (a new epoch), ` b` when the kept generation's `buffer/` holds a file, and ` J`
       (recount the counters), padded with spaces to 128 bytes: for example `1:5e0c7a21 b J` (STORAGE_FORMAT.md
       §4.2).
    5. Read the database once (until then `checkIntegrity()` says `pendingRecovery`), run `checkIntegrity()`; then
       remove the other generation's directory.
- **A database's `FORMAT`** is invalid and `CURRENT` and its generation's metadata don't prove the identity: as for
  `CURRENT`, `restore()` is the way out (it rewrites `FORMAT`).
- **A database's rules file** (`generations/N/rules`) is invalid: writes and `getRules()` stop, reads go on.
  `setRules()` with the rules you want writes it again (§8); `restore()` brings back the backup's.
- **A pending transaction can't be verified** (§9): a data file is shorter than it was when the transaction
  began, or holds other bytes there, or the state record is damaged while a transaction is open. Nothing is cut
  on a guess: `restore()` from a backup is the way out (it starts a new generation and logs
  `transaction-discarded`).

## 6. Leftovers

Files noneDB keeps and never removes on its own, because nothing proves they are garbage:

| Leftover | Where | When it can go |
|---|---|---|
| An unreferenced generation | `generations/{N}/` other than `CURRENT`'s: an interrupted generation switch, or the damaged generations a restore kept | Once you have checked it holds nothing you need (§5). `checkIntegrity()` reports it (`generation` mismatch); `getMetrics()` counts it under `bytes.other` |
| A set-aside shard file | `segments/s{N}.jsonl.orphan.{YmdHis}`: a shard file the shard list didn't name, found when that shard was created again | After inspection; `getDBs($name)` lists it (`orphanFiles`) |
| Quarantine files | `recovery/q.*.bin`: bytes cut from a data or buffer file (a torn tail, a damaged line, what a killed transaction had appended: `txn-undo`), verified copies | When the recovery log's events about them are understood; `dropDB()` removes them with the database |
| A commit marker | `.nonedb-maintenance/txn/{id}`: a transaction over several databases committed, and a process died before every database was marked done. `{id}.tmp…` beside it: a process was killed before the rename that commits | Never by hand: the next session of each database completes it, and the marker goes when no database names it (key maintenance removes the ones that are left: one whose databases were all done when the process died, and one that stayed because the lock file of one of its databases could not be read at that moment, as on Windows while another process writes that database). A temp file goes with the undo of the transaction's databases, or with key maintenance. A marker that holds no record of its transaction, or a record that contradicts it (a database of it answers `FORMAT_DAMAGED`: a damaged marker, or one changed by hand), is never removed by the engine: nothing is decided on it |
| Retained sources of a migration | `.nonedb-retained/{runId}/` | `noneDB-migrate.php --dir=… --backup-dir=… --cleanup=RUNID`, with the key set (MIGRATION.md) |

Remove leftovers only while no process uses the database.

## 7. Deployment checklist

- PHP 8.1–8.5 with `json` (and `mbstring` for Unicode case folding in `like`), a `memory_limit` of at least `16M`
  for the library itself (§10).
- `dbDir` on a local file system, outside the web root; owned by the user PHP runs as. Files `0640`,
  directories `0750` by default (`filePermissions`, `directoryPermissions`); group access for a second user
  (CLI, cron) works through the group.
- `durability`: `durable` on Linux where a power loss must not lose acknowledged writes (every write waits for
  the disk); `performance` otherwise.
- `lockTimeout` that covers your longest write and your backups.
- `cacheMemoryLimit`: the default (half of `memory_limit`) for web requests; more for long-running workers on
  large databases.
- `autoCreateDB` `false` in production.
- Backups (BACKUP_RESTORE.md) and a restore drill.
- Monitoring: `getMetrics()` (§1), `checkIntegrity()` after unclean shutdowns (§2).
- After key maintenance, restart long-running processes.
- Databases with an expiry rule that are seldom written: a cron job that calls `purgeExpired()` (§8).
- A new version of noneDB: stop every process of the old one first. Two versions on one store rewrite each other's index files,
  and noneDB 4.0.0 doesn't know the rules of 4.1 (§8) nor its transactions (§9).
- Transactions: callbacks that are short and wait for nothing (they hold every database they name), a
  `lockTimeout` that covers the longest one, and in durable mode a disk that takes three syncs per small
  transaction (§9).
- Upgrading from noneDB 1.x–3.x: MIGRATION.md (the engine refuses the old files until they are migrated).

## 8. Rules and expiring records

The rules of a database (unique values, a schema, an expiry: API.md "Rules") are checked by every write of
noneDB 4.1 under the database's exclusive lock.

- **Expiry.** A write that appends data purges the records that are due, a part at a time (at most
  10 000 records per write, segment by segment; the time of the next expiry is kept in `ttl.next`). A database that is seldom written
  keeps its expired records until a write or `purgeExpired()` comes: call it from a cron job.

  ```php
  // cron, every few minutes
  $db->purgeExpired("sessions");   // ["n" => deleted]
  ```

  Reads don't hide expired records. `ttl.next` is not synced: after a power loss it may be missing (the next
  write looks again) or out of date, and the automatic purge then comes later than due. Nothing is lost, and
  `purgeExpired()` always purges every expired record.
- **Changing rules.** `setRules()` checks the records already there first and changes nothing when one breaks a
  new rule (`violations`, the first `keys`): fix those records, then set the rules. A unique rule on a large
  database reads every value of its fields once (in parts that fit the cache limit).
- **noneDB 4.0.0** doesn't know rules. A 4.0.0 process would write records that break them, switch the database
  to shards without its rules file, and back it up without it: stop every 4.0.0 process before setting rules
  (§7). `checkIntegrity()` finds records that break the rules (§2).
- **A damaged rules file** stops writes (`FORMAT_DAMAGED`; reads, `getMetrics()` and `checkIntegrity()` go on).
  `setRules()` with the intended rules replaces it.

## 9. Transactions

`transaction()` and `bulkWrite()` (API.md "Transactions") are all or nothing, also when the process dies. What
that means for the people who run the store:

- **Locks.** A transaction holds every database it names, exclusively, from before its callback until its
  commit. Every other process waits, and fails with `LOCK_FAILED` after its own `lockTimeout`. A callback that
  calls a network service holds its databases for as long as that service takes. `locks.waited` and
  `locks.timeouts` of `getMetrics()` show it.
- **A killed process** leaves the databases it had written *pending* when it died before its commit. Nothing has
  to be done: the next session of any process, of any kind, undoes the transaction (or completes it, when the
  commit was reached) before it reads or writes. What it cuts off goes to a quarantine file first (recovery log:
  `txn-undo`, then `transaction-rolled-back` or `transaction-completed`). Until then `checkIntegrity()` answers
  `ok` false with `pendingRecovery` true and `transaction` `['id' => ..., 'state' => 'pending']`, and
  `getMetrics($db)['database']['state']['recoveryPending']` is true: neither of the two changes anything. The
  undo takes time and disk in proportion to what the transaction had written (it copies those bytes).
- **Several databases** are committed at one moment: the creation of the file `.nonedb-maintenance/txn/{id}` in
  `dbDir`. It is removed when every database of the transaction is done; one that a dead process left is completed
  and removed as §6 says. Don't remove them by hand, and include the directory when you copy a store by other means
  than `backup()`.
- **A pending transaction that can't be undone** stops the database with `FORMAT_DAMAGED` (§5 says when); nothing
  is cut on a guess, and `restore()` from a backup is the way out.
- **Backups** are taken of a recovered database (a `backup()` is a session: it recovers first) and hold no trace
  of a transaction; transactions don't change their format.
- **Durable mode** syncs `2F + 1` times for a transaction that appends to F data files of one database, and
  `N + 2F + 2` times over all of them when it writes to N databases (DURABILITY.md §3.1). A `bulkWrite()` of
  1200 updates of one segment costs 3 syncs where 1200 single updates cost 1200; a `bulkWrite()` of one entry
  costs 3 where the single call costs 1.
- **Performance mode and a power loss:** nothing is promised (DURABILITY.md §1). The undo after the restart may
  cut lines written in the last seconds before the loss; they are in quarantine.
- **noneDB 4.0.0 on the same store.** 4.0.0 knows no transactions. A database with a pending transaction
  answers every call of 4.0.0 with `MAINTENANCE_IN_PROGRESS`, and 4.0.0 changes nothing in it; the first session
  of 4.1 puts the database back and 4.0.0 works again. One operation of 4.0.0 is harmful: its `migrateKey()`
  clears the mark that says "pending" without undoing anything. 4.1 then finds the transaction *abandoned*: it
  never undoes it (what the transaction wrote has become data that later writes may rest on),
  `checkIntegrity()` answers `ok` false with `transaction.state` `abandoned`, and the next transaction,
  `bulkWrite()` or key operation of 4.1 logs `transaction-abandoned` and closes it. The records of an abandoned
  transaction are a part of what the killed process meant to write: compare them with its source by hand. Run key
  operations with 4.1 only, and move every process to 4.1 before the first transaction.
- **Without shards** the keys of the inserts a transaction took back are given to the next inserts; a sharded
  database leaves them unused. Don't keep a key a callback saw before its transaction committed.

## 10. Memory to load the library

Without opcache (the command line, or a server that runs without it), every process compiles `noneDB.php`: PHP
holds the file's text and its syntax tree while it compiles, then keeps the compiled code. Measured on PHP 8.1 to
8.5 (macOS, Linux):

- Loading takes **less than 12 MiB** over what the process held before (10.7–10.8 MiB; PHP itself starts with
  about 0.4 MiB) and keeps about 4.5 MiB of compiled code.
- PHP counts `memory_limit` in chunks of 2 MiB, and what a process holds before it loads anything depends on how PHP
  was built and which extensions it loads. Loading fills 12 MiB of chunks with the PHP builds of macOS and of
  Docker's `php` images, within 1 MiB, and needs one chunk more with the PHP 8.5 of GitHub's Ubuntu runners: give the
  library a **`memory_limit` of at least `16M`**. A small query runs in it too: 10 000 records in shards of 100, a
  `find()` by a field and a `sum()` (`tests/Integration/LoadMemoryTest.php` runs both in processes of their own).
- With opcache the compiled code stays in shared memory: the process that compiles the file keeps about 0.4 MiB of it.
  That process peaks higher, at about 14 MiB, and needs a `memory_limit` of `22M` (PHP 8.4 and 8.5): the first request after a server starts or the file changes, and every command-line process when
  `opcache.enable_cli` is on.

What a query needs comes on top: the cache (`cacheMemoryLimit`, CONFIGURATION.md) and the records it holds. The
sizes in these documents are measured at PHP's default `memory_limit` of `128M`.

`noneDB.php` leaves out the comments of its internal classes (`tools/build.php`; about 0.5 MiB less at the peak
of loading): each becomes the newlines it spanned, so the line an error names is the line of the build with
comments. The file header and the public classes `noneDB` and `noneDBQuery` keep theirs, for editors.
`noneDB-migrate.php` is built the same way.
