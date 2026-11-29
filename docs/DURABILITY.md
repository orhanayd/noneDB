# noneDB 4 Durability Contract

**Engine:** noneDB 4.1.0 · **Status:** normative

This document defines:
- what a successful, failed or uncertain write means;
- which syncs each mode performs, and in which order;
- what `getDurability()` reports.

File formats and state machines are in [STORAGE_FORMAT.md](STORAGE_FORMAT.md).

---

## 1. Modes

| Mode | Setting | Guarantee |
|---|---|---|
| Performance (default) | `'durability' => 'performance'` | **Process crash:** a write that returned success stays applied after the process dies (SIGKILL, fatal error), as long as the operating system keeps running. Recovery is deterministic: complete lines roll forward, unterminated lines are never records, keys are never reused, and indexes are rebuilt from the data when they don't fit it. **Power loss:** no guarantee. Recent writes may be lost; damage is detected and recovered on a best-effort basis, and `checkIntegrity()` reports what remains. |
| Durable | `'durability' => 'durable'` | Everything in performance mode, **plus power loss:** a write that returned success is on stable storage, provided the file system and device honour `fsync`. Every sync the operation needs (§3) is performed. If one fails, the operation does not report success (§2); a cleanup sync after the commit point is the exception (§6). |

Durable mode is never silently downgraded:

| Platform | Durable mode |
|---|---|
| Linux, local file system (ext4, xfs, btrfs) | Supported. CI tests the real sync paths. |
| macOS | **Refused** with `UNSUPPORTED_DURABILITY` at construction. PHP's `fsync()` does not flush the drive cache, and PHP cannot call `F_FULLFSYNC`. |
| Windows | **Refused** with `UNSUPPORTED_DURABILITY`. A directory cannot be synced, so a new file or a rename is not durable. |
| Network file systems (NFS, SMB), stream wrappers | Not supported in either mode: `flock` and atomic rename are not reliable there. |

A wrong `durability` value is an `InvalidArgumentException`, and so is a misspelled setting name
(CONFIGURATION.md "Settings"): a typo never means performance mode.

The key maintenance methods (`migrateKey()`, `registerKey()`, `repairStore()`) take the same choice as an
option, `['durability' => 'durable']`, with the same validation (default `'performance'`).

## 2. Outcomes

Every write operation has one **commit point** (§3). It ends in exactly one of three outcomes:

| Outcome | When | Caller sees |
|---|---|---|
| **committed** | The commit point was reached and every sync the mode requires succeeded, cleanup after the commit point aside (§6). | Success. |
| **rolled back** | The failure happened **before** the commit point and the undo completed. In durable mode, "completed" includes the sync of the undo itself (the `ftruncate` and its `fsync`). In performance mode, the undo is guaranteed at the process and operating-system level only. | `DURABILITY_FAILED` when a sync failed; otherwise the original error. Nothing of the operation is applied. |
| **unknown** | The failure happened **after** the commit point (for example, the directory sync after a rename failed), or the undo or its sync could not be completed. | `OUTCOME_UNKNOWN`. The next access recovers the database and decides. The caller must read the state again before retrying. |

- An operation never returns success in the rolled-back or unknown cases.
- A rollback is never claimed when its sync did not succeed.
- `getDurability()['lastOperation']['outcome']` is `committed`, `rolled_back` or `unknown`.
- An *operation* is one public write call (`insert`, `update`, `delete`, `bulkWrite`, `createDB`, `dropDB`, `flush`,
  `compact`, `convertToSharded`, `restore`, `setRules`, `purgeExpired`, `transaction`, the index methods, the query
  builder's writes (`update`, `delete`, `removeFields`, `findOneAndUpdate`, `findOneAndDelete`, ...), and `recovery`
  for recovery work a read had to do; §6 lists the names). A call that wrote nothing (an update that matched no
  record, or one refused before it wrote anything) is not one and leaves the report as it was. Work deferred until
  an operation committed (auto-compaction, a buffer flush, a migration to shards, a purge of expired records) is no
  operation of its own and part of no operation's outcome: its failure is logged (`deferred-failed`) and retried.
- An unknown outcome also sets `J` in the state record: the next session recovers the whole database.
- A transaction (§3.1) whose undo could not finish in the process is *rolled back* all the same, with
  `pendingRecovery` true in the report: its journal says exactly what to undo, and the next session of any process
  does it before it reads or writes anything. Nothing of the transaction is ever visible.

## 3. Commit points and sync order

"Sync file" = `fsync` of the file. "Sync dir" = `fsync` of its directory. Performance mode performs none of them. Durable mode performs all of them, in the order listed; the operation's commit point is marked **⇒**.

| Operation | Steps (durable mode) |
|---|---|
| Append to an existing data or buffer file | Write the lines and check the byte count and `fflush` → sync file **⇒ committed** |
| Append that creates the file (new shard, new buffer) | Create and write → sync file → sync dir **⇒ committed** |
| Set a state-record flag (`b`, `c`, `d`, `m`, `g`, `j`, `J`) or a new epoch | Write the 128-byte record → sync file. This always happens **before** the data change it protects. Clearing a flag needs no sync. |
| Atomic replacement (`FORMAT`, `CURRENT`, `metadata`, `shards.json`, `indexes.json`, `rules`, STORE copies, journal) | Write the temp file → sync file → rename **⇒ committed in the process** → sync dir **⇒ durable**. A failing dir sync after the rename is *unknown*. |
| Buffer flush (STORAGE_FORMAT §5.1) | Rename `pending.jsonl` to `flushing.{K}.jsonl` → sync dir, before any of its records gets a key → insert them with the keys from K on (appends above) **⇒** → remove `flushing.{K}.jsonl`. A failure after the rename and before the commit leaves the records in that file (still acknowledged, `b` still set): the next session flushes them with those keys. A flush that fails so in the process (an error, not its death) is *rolled back* (none of them got a key) and moves the generation. |
| New directory | `mkdir` → sync its parent directory, for every directory created (a generation, `segments/`, `buffer/`, `recovery/`, dbDir itself) |
| Sharded write session | Set `j` (synced) → an insert reserves keys in `shards.json` (atomic replacement) → append (above) **⇒** → a delete writes `shards.json` → clear `j`. An update writes no `shards.json`. |
| Segment compaction (STORAGE_FORMAT §6.2) | New epoch (synced) → remove the checkpoint → temp data file, sync file → rename **⇒** → sync dir → fresh checkpoint |
| Generation switch (STORAGE_FORMAT §5.2) | PREPARE: every file synced, every new directory synced into its parent → INTENT record (synced) → CURRENT replacement **⇒** → CLEANUP → sync `generations/` → DONE. `g` is cleared only after that sync; if it fails, `g` stays and the next session finishes the cleanup. A failure during PREPARE removes the new generation. |
| Database creation (STORAGE_FORMAT §8.1) | `c` record (synced) → sync dbDir (the directory's entry) → generation 1, `CURRENT` (each file and new directory synced) → `FORMAT` (atomic replacement) **⇒** when its dir sync succeeded → clear `c` |
| Database drop (STORAGE_FORMAT §8.2) | `d` and a new epoch (one record, synced) → remove `FORMAT` → sync dir **⇒** → remove the rest → sync dir → clear `d`. `d` stays when that last sync fails (the next session finishes the drop). If the `d` record can't be synced, or `FORMAT` can't be removed (`dropDB()` answers `success` false), `d` is withdrawn by a synced record (*rolled back*); if that fails too, *unknown*. |
| Quarantine before a cut (STORAGE_FORMAT §7.2) | Copy → sync file → rename → sync dir → read back and verify, all **before** the source is cut. A failed sync: nothing is cut, the write fails (*rolled back*). |
| Backup (STORAGE_FORMAT §10.2) | The database is not written. Every copied file synced, every new directory synced into its parent → `manifest.json` (atomic replacement) **⇒** |
| Restore (STORAGE_FORMAT §10.3) | PREPARE: every file of X with the sync of its kind (data and buffer files and `rules` synced in both modes, as replaced files) → a present database: the generation-switch row; an absent one: the creation row; a damaged one: the state record with a new epoch (synced) → `CURRENT` replacement **⇒** → `FORMAT` replacement when it was invalid |
| Maintenance (STORAGE_FORMAT §9) | journal `STARTED` (atomic replacement; a rotation) → `m` + epoch records (synced) → work (a rotation's renames, then sync dbDir) → journal `COMMITTED` (atomic replacement) **⇒** → STORE copies → clear `m` (synced) → remove the journal → sync its directory. A failure before the commit keeps the journal open: the store stays closed until the maintenance is run again (it continues) or aborted. Only a rotation whose verification fails undoes its renames and closes the journal. A failure after the commit: `MAINTENANCE_IN_PROGRESS` (run it again); a failed dir sync of the journal's commit or removal, or of a STORE copy: *unknown*. |

### 3.1 Transactions

`transaction()` and `bulkWrite()` write through a journal in the database's `LOCK` file (STORAGE_FORMAT §4.2.1, §7.4). With F the data files the transaction appends to in one database and N the databases it writes to:

| Step | Durable mode |
|---|---|
| Begin, before the first append: the state record with `m`, the journal header, the first file's line (one write) | sync `LOCK` |
| The first append to another file, or a derived file written while the transaction has appended to its segment: one journal line | sync `LOCK`, then the append or the file |
| The appends | no sync of their own: the commit syncs each data file once |
| Commit, one database written | sync every data file (F) and the directory of every file created → the state record without `m` and an empty header (one write) **⇒** → sync `LOCK`. A data file that can't be synced: `DURABILITY_FAILED`, the transaction is undone. The record's own sync failing: *unknown*. |
| Commit, several databases written | sync every data file of every database → write the marker's record into its temp file and sync it → rename it to `.nonedb-maintenance/txn/{id}` **⇒** → sync the marker's directory (failing: *unknown*; the databases stay pending and the next session reads the marker) → each database: the state record without `m`, synced → remove the marker. A record that can't be written or renamed, or whose sync fails (`DURABILITY_FAILED`): the transaction is undone. |
| Undo in the process | remove the derived files of the journal, cut every file back (synced), the state record without `m` (synced). A step that fails leaves the database pending: *rolled back*, `pendingRecovery`. |
| Recovery of a pending database (§5) | cut the files (quarantine first), then sync every data file of the journal that is there, cut by this recovery or found at its size (an undo may have cut it without its sync) → the state record without `m` (synced). A sync that fails stops the session with `DURABILITY_FAILED`; the next session recovers again, or finds it done. |
| Recovery of a pending database whose marker holds the record of its transaction, and the record agrees with the databases (§5): it is completed | sync the marker, its directory, and the two directories above it (`txn/` in `.nonedb-maintenance/`, that in the store's directory): the process that made the marker may have died before the sync of its directory, that sync may have failed, or it made the marker in performance mode → the state record without `m` (synced) → sync the `LOCK` of every other database of the marker's `declared` list (its End write may be written and not yet synced) → remove the marker. A sync of the marker or of its directory that fails stops the session with `DURABILITY_FAILED`, and the database stays pending; the record's own sync failing stops it too. A `LOCK` of another database that can't be synced leaves the marker where it is, and fails nothing. |

- Syncs: one database, `2F + 1` (begin, a line for each further file, each data file once, the commit); several, `N + 2F + 2` over all of them, the marker and its directory included. A `bulkWrite()` of 1200 updates in one segment takes 3 syncs where 1200 single updates take 1200 (2400 in a sharded database, whose every write also syncs its `j` flag); a `bulkWrite()` of one entry takes 3 where the single call takes 1 (2 in a sharded database).
- These are the syncs of the journal and of the data. In the sharded layout the shard list comes on top, as for every write there: `shards.json` is replaced durably by each write of the transaction that changes its counters, an insert or a delete (its temp file and its directory). The journal flag `j` of a shard (§5) is not written inside a transaction: the shard's line in the journal covers its counters.
- Performance mode syncs none of this and writes the same bytes: after a process crash the journal undoes the transaction (§5); after a power loss nothing is promised (§1).
- A transaction that wrote nothing writes nothing to `LOCK`. One that wrote to one database makes no marker.

Checkpoints and secondary indexes are **derived files**:
- they are written by atomic replacement but never synced, in either mode;
- they are validated against the data when loaded (`s`, `h`, `e`), so losing or corrupting one only costs a rebuild.

**Performance mode** syncs nothing for its own guarantee, with four exceptions that cost one sync per rare
operation and keep a power loss from taking a whole data file, the list of shards or the rules:
- a data file that is **replaced** (compaction, the shard files of a generation switch) is synced before
  its rename; if that sync fails the replacement is not made (`DURABILITY_FAILED`, *rolled back*); its
  directory is synced after the rename, and a failure there is not an error in performance mode;
- a **quarantine copy** is synced; a failed sync is reported in the recovery log (`powerLossDurable`), the
  cut goes ahead;
- `shards.json` is synced, with its directory, when compaction removes empty shards and when it is rebuilt;
- `rules` is synced, with its directory, whenever `setRules()` writes it: nothing could derive it again, and an
  invalid file stops every write (STORAGE_FORMAT §5.1).
`required` stays empty in performance mode: these syncs make no claim.

## 4. Undo on failure

- **Append failure** (an `fwrite` that makes no progress, failed `fflush`, failed sync file, failed dir sync of a created file): the appended bytes are cut back to the recorded size (`undoAppend`). A file the append created is cut to zero bytes, never removed, so the cut needs no directory sync.
  - In durable mode, the truncation is synced as well.
  - If the cut or its sync fails, the outcome is *unknown*: `OUTCOME_UNKNOWN`, and `J` is set so the next session recovers.
- **Rollback scope:** an exception that leaves the outermost exclusive `withLock()` cuts every file the scope appended to back to its recorded size.
  - The same rules apply: synced cuts in durable mode, *unknown* when a cut fails.
  - What the scope derived from its appends goes with them. A checkpoint or an index written between the scope's first append to a segment and the rollback is removed (a global index: between its first append to any segment); the next use makes it again from the data. One written before that describes committed lines only and stays. A derived file that can't be removed makes the outcome *unknown*, as a cut that fails does; the recovery of the next session removes it, and fails until it can (STORAGE_FORMAT.md §7.3).
  - These files are removed before the first file is cut. A process that dies in the middle of a rollback therefore never leaves a checkpoint or an index that describes lines which are gone (bytes written there later could make it fit again); what it leaves in the data is what a process killed inside the write leaves (§5).
  - In the sharded layout the counters of deleted records in `shards.json` are put back to what they were before the scope. The other counters are counted from the data.
- **Replacement failure before the rename:** the temp file is removed and the target is unchanged. The outcome is *rolled back*.
- **Replacement failure after the rename:** the outcome is *unknown*. In-process state treats the new file as current; the next process decides by reading the disk.

## 5. Process crash recovery (both modes)

Recovery runs at the next lock acquisition. Data is not returned before it completes.

| Condition | Handling |
|---|---|
| Unterminated tail | Ignored by readers; quarantined and cut by the next writer. |
| Complete lines past a checkpoint | Replayed (roll forward). |
| `j` / `J` | Shard counters recounted from the data. `J` (all segments): the derived files nothing bears out are removed (STORAGE_FORMAT §7.3). |
| `g` | Generation recovery (STORAGE_FORMAT §5.2). |
| `c` / `d` | Creation is undone; a drop is finished (STORAGE_FORMAT §8.3). |
| `m` and an open transaction header of the record's epoch (a **pending** transaction) | Undone, or completed when its marker holds the sealed record of its transaction and the record agrees with the databases (STORAGE_FORMAT §7.4; a marker that holds anything else commits nothing, one that can't be read stops the session, a record that contradicts the databases decides nothing: `FORMAT_DAMAGED`): the files cut back to their sizes before it (the bytes to quarantine first), the derived files it wrote removed, a new lock epoch. Before any other recovery, by a session of any kind. |
| `m` or an open maintenance journal | Closed until the maintenance is run again. |

**What is atomic under SIGKILL:** `transaction()`, over every database it names, and `bulkWrite()`. After a kill at any point the databases hold everything they wrote or nothing of it; the next session of any process sees to that before it does anything else.

**What is not:** any other call that writes several records: `insert()` of a list, `update()` and `increment()` by
filter, an upsert that matched several records, `delete()` by filter, `purgeExpired()`. A prefix of it may be
applied; inside `transaction()` it is atomic.
- Calling it again after a kill applies it again to the records already done (an `increment()` of every match adds
  twice to those).
- A call that writes one record (an `increment()` of one key, an upsert that inserts, `findOneAndUpdate()`,
  `findOneAndDelete()`) appends one line: after a kill the record is either as before or as after.
- In the sharded layout keys are reserved before data, so no key is reused. In the single layout the key of a line
  that never became a record (torn, or rolled back) goes to the next insert; no reader ever saw it.
- The record counters and the indexes are recomputed from what was applied. `deletedCount` (a statistic of the sharded layout: `getShardInfo()`, `compact()['freedSlots']`) is not: it counts the deletes of calls that finished, so the deletes a killed call had applied are missing from it until the next `compact()` sets it to 0.
- An exception (as opposed to a kill) rolls the whole scope back (§4).

## 6. `getDurability()`

<!-- doctest: skip -->
```php
[
    'mode'          => 'performance' | 'durable',            // this instance
    'platform'      => ['os' => 'Linux', 'durableSupported' => true, 'notes' => [...]],
    'lastOperation' => null | ['op' => 'insert', 'db' => 'users',
                        'outcome' => 'committed' | 'rolled_back' | 'unknown',
                        'required' => ['file', 'dir'], 'completed' => ['file', 'dir'], 'reason' => null],
                        // a transaction: 'op' => 'transaction', 'dbs' => ['accounts', 'ledger'], 'pendingRecovery' => false
    'lastSyncError' => null | ['path' => ..., 'op' => 'file' | 'dir', 'time' => ...],
    'syncs'         => ['file' => int, 'dir' => int, 'failed' => int],
]
```

- `lastOperation` is the last write operation of the **process** (§2), whichever instance ran it; `null`
  before the first one.
- A transaction is one operation: `op` `transaction`, `db` its first database, `dbs` all of them (the writes inside
  are not operations of their own). `pendingRecovery` is true when its undo could not finish (§2). A `bulkWrite()`
  outside a transaction has `op` `bulkWrite` and the members every operation has, plus `pendingRecovery` (true)
  only when its undo could not finish.
- `op` names the public call: `insert`, `update` (also an upsert, `increment()`, `decrement()` and the query
  builder's `update()`/`modify()`/`upsert()`), `delete`, `removeFields`, `bulkWrite`, `findOneAndUpdate`,
  `findOneAndDelete`, `setRules`, `purgeExpired`, and the maintenance calls.
- `recovery` is an operation too: what a session puts in order for a writer that failed or died, before it does
  its own work (§5). It follows a write that failed and was rolled back (in a sharded database the next session, a
  read included, validates the shards that write had named), never one that was refused: a refusal is an answer
  and leaves nothing to recover. Read `lastOperation` right after the call it is about.
- `required` lists the kinds of sync the last operation needed in this mode. It is empty in performance mode.
- `completed` lists the kinds whose every sync up to the commit succeeded. A cleanup sync after the commit point that
  fails (`generations/` after a switch, the last one of a drop) changes neither `completed` nor the outcome: the call
  returns success, `g` or `d` stays for the next session, and `lastSyncError` shows it.
- `outcome` follows §2; `reason` is the exception's message when the operation failed.
- `platform.notes` says why durable mode is not supported where it isn't (empty on Linux).
- `syncs` and `lastSyncError` count every sync of the process, the ones performance mode does too.
- Paths are relative to `dbDir`. No key material appears.

## 7. Tests (summary)

- **Every row of §3:** the failure of each sync is injected through the sync hook. The test checks the outcome, the exception code and the record set after the database is reopened, compared with the independent model (`tests/Crash/DurabilityContractTest.php`).
- **The crash and fault matrix** (`tests/Crash/FaultMatrixTest.php`): every write operation killed at every step and hit by every kind of I/O error; the reopened record set must be one of the states the operation may leave.
- **Every state-machine step in STORAGE_FORMAT:** SIGKILL before and after the step. The reopened database must be one of the two consistent states.
- **Transactions (§3.1):** every sync of the table fails in turn, for one database and for several, and the counts `2F + 1` and `N + 2F + 2` are counted (`tests/Crash/TransactionDurabilityTest.php`, with the real `fsync()` in `tests/Crash/TransactionDurabilityLinuxTest.php`); every sync of a recovery fails in turn as well; a process killed at every step of a transaction and of its recovery leaves every database before or every database after (`tests/Crash/TransactionCrashTest.php`); transfers between databases under random kills keep their sum (`tests/Concurrency/TransactionConcurrencyTest.php`).
- **Durable mode on Linux:** tested in CI and in docker. On macOS and Windows, the `UNSUPPORTED_DURABILITY` refusal is tested.
- **Power loss:** simulated by placing the artefacts it can leave (zero-length files, NUL regions, missing renames). Each is checked to be recovered or reported.
