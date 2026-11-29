# noneDB 4 Performance

**Engine:** noneDB 4.1.0 against the released 4.0.0 · **Measured:** 2026-11-29 on one machine (Apple M2,
macOS 15.8, PHP 8.4.17); in Linux containers (Docker, PHP 8.4 and 8.5) where a section says so

This document covers what is measured and against what, the results and the known limits. The numbers come from
the scripts of §8; a few come from one-off measurements of the same day, named where they appear.

**The baseline** is the released 4.0.0 (`git show v4.0.0:noneDB.php`), run on the same machine in the same session.

---

## 1. Summary

- **The performance gate** (§2): two independent runs of 66 workloads against 4.0.0.
  - 43 workloads are verified improvements and 21 show no verified change.
  - 1 is a finding: reading every record of 10,000 is 0.3–0.5% slower, with 0.03% fewer PHP instructions.
  - 1 has a memory verdict from a 64 KiB step of PHP's own memory; the operation holds 1,040 bytes more.
  - No time regression. The default settings execute fewer PHP instructions per operation: 10% fewer for a find
    by key, 9% for an insert, 7% for a delete, 2% for an update.
- **Ten million records** (§3): level with 4.0.0. A query process runs at PHP's default `memory_limit` of 128M
  (peak 68–114 MiB); a new process peaks 2–4 MiB higher than with 4.0.0 (the larger library it compiles).
- **noneDB and SQLite** (§5): SQLite is faster everywhere. noneDB needs no extension, and its files are lines
  of JSON.
- **Durable mode** (§6, §9): a write waits for its sync (about 0.35 ms in a Linux container). A `bulkWrite()` or
  `transaction()` of many entries in one data file takes 3 syncs: 1,200 updates in 17–19 ms where 1,200 single
  updates take 271 ms.
- **A sort larger than memory** (§9): a sorted `cursor()` over 1,000,000 records runs at 128M (peak 75 MiB).

## 2. The performance gate

`tests/Performance/perf_gate.php` compares two libraries workload by workload.

**Method**
- **Alternation:** the baseline and the candidate run alternately (ABBA). Each run is a child process on a fresh
  copy of a fixture built by the same library. The shard matrix reuses one fixture per library: its lookups run
  before its inserts. Seeds are fixed.
- **Runs:** 40 per library and workload (30 for the concurrent ones).
- **Kinds of workload:**
  - *warm*: k timed operations after 3 untimed ones;
  - *cold*: a new instance and its first operation;
  - *bulk*: one timed operation after one key lookup.
- **Statistics:**
  - Ratio = candidate / baseline (> 1 is slower), with a 99% bootstrap confidence interval of the median ratio.
  - A one-sided Mann-Whitney test and the Hodges-Lehmann shift.
  - p95 values pool up to 200 latencies per run, and use a cluster bootstrap over runs.
- **A regression** must show in two independent runs. It is one of:
  - a median more than 5% slower and significant (p < 0.01 and CI above 1);
  - a p95 more than 5% slower with its CI above 1;
  - a throughput CI entirely below 0.95 (concurrent workloads);
  - peak memory more than 5% and more than 64 KiB higher.

  A significant slowdown of 5% or less is a **finding**, explained here and not counted.
- **Fixed costs of the fail-closed store** are judged against absolute budgets, not a ratio:
  - 0.25 ms for a cold workload (a new instance and its first operation);
  - 0.1 ms for `find_missing_db_warm` (a read of a database that doesn't exist: the directory is checked every
    time);
  - 0.1 ms for `find_key_after_epoch_change`.

  A time regression within its budget in both runs is reported as "within budget".
- **Settings:** performance mode; child processes with `memory_limit=-1`; the operating system's file cache warm.

**Result** (4.1.0 against 4.0.0, 2 × 24 minutes, Apple M2, macOS 15.8, PHP 8.4.17, load about 2): 43 verified
improvements, 21 workloads with no verified change, 1 finding (`find_all_10k`, +0.3% / +0.5%) and 1 memory verdict
(`sharded_compact_10k`, from a 64 KiB step of PHP's own memory, below); no time regression. Cold operations, the shard
matrix and the concurrent workloads are as fast as in 4.0.0 or faster.

| Workload | 4.0.0 median per run | Ratio run 1 [99% CI] | Ratio run 2 [99% CI] | p95 ratio (1 / 2) | Memory ratio (1) | Verdict |
|---|---|---|---|---|---|---|
| `find_key_warm` | 79.834 ms | 0.947 [0.937, 0.953] | 0.945 [0.939, 0.952] | 0.967 / 0.958 | 0.966 | improvement |
| `insert_one_100_warm` | 14.096 ms | 0.969 [0.952, 0.980] | 0.967 [0.959, 0.980] | 0.969 / 0.969 | 1.017 | improvement |
| `insert_one_10k_warm` | 3.783 ms | 0.965 [0.936, 0.993] | 0.965 [0.940, 0.978] | 0.984 / 0.980 | 1.000 | improvement |
| `update_one_10k_warm` | 4.721 ms | 1.000 [0.979, 1.030] | 1.008 [0.987, 1.025] | 1.046 / 1.016 | 0.975 | no verified change |
| `delete_one_10k_warm` | 10.616 ms | 0.976 [0.960, 0.992] | 0.978 [0.968, 0.987] | 1.039 / 0.962 | 0.852 | improvement |
| `insert_one_indexed_warm` | 3.944 ms | 0.928 [0.896, 0.957] | 0.923 [0.900, 0.945] | 0.949 / 0.930 | 1.000 | improvement |
| `update_indexed_10k_warm` | 46.693 ms | 0.950 [0.935, 0.960] | 0.956 [0.946, 0.965] | 0.954 / 0.971 | 0.986 | improvement |
| `range_indexed_warm` | 74.704 ms | 0.959 [0.955, 0.964] | 0.959 [0.957, 0.961] | 0.943 / 0.960 | 0.999 | improvement |
| `find_indexed_eq_warm` | 40.520 ms | 0.985 [0.979, 0.995] | 0.983 [0.981, 0.985] | 1.004 / 0.982 | 0.997 | improvement |
| `count_filter_warm` | 160.802 ms | 0.969 [0.965, 0.971] | 0.970 [0.968, 0.973] | 0.971 / 0.973 | 1.000 | improvement |
| `sort_limit_warm` | 176.569 ms | 0.996 [0.993, 0.998] | 0.996 [0.995, 0.999] | 0.995 / 1.003 | 1.000 | improvement |
| `within_bbox_warm` | 44.913 ms | 0.980 [0.978, 0.982] | 0.980 [0.979, 0.982] | 0.983 / 0.980 | 0.998 | improvement |
| `within_distance_warm` | 37.858 ms | 0.979 [0.977, 0.982] | 0.981 [0.978, 0.983] | 0.983 / 0.984 | 0.997 | improvement |
| `nearest_warm` | 156.030 ms | 0.985 [0.983, 0.987] | 0.986 [0.984, 0.987] | 0.989 / 0.989 | 1.006 | improvement |
| `sharded_find_key_warm` | 91.299 ms | 0.949 [0.946, 0.952] | 0.950 [0.946, 0.954] | 0.957 / 0.959 | 0.997 | improvement |
| `sharded_find_indexed_warm` | 44.497 ms | 0.979 [0.977, 0.982] | 0.978 [0.977, 0.980] | 0.981 / 0.978 | 0.996 | improvement |
| `sharded_insert_one_warm` | 37.263 ms | 0.979 [0.958, 0.993] | 0.961 [0.947, 0.996] | 0.984 / 0.984 | 1.005 | improvement |
| `find_missing_db_warm` | 40.152 ms | 0.998 [0.995, 1.000] | 0.995 [0.994, 0.998] | 1.016 / 0.996 | 0.988 | no verified change |
| `find_key_after_epoch_change` | 24.488 ms | 0.995 [0.993, 0.996] | 0.995 [0.993, 0.996] | 0.988 / 0.994 | 0.965 | improvement |
| `find_key_cold` | 1.026 ms | 0.984 [0.970, 0.993] | 0.987 [0.979, 0.995] | - | 0.980 | improvement |
| `insert_one_cold` | 1.166 ms | 0.977 [0.967, 0.985] | 0.979 [0.968, 0.986] | - | 1.309 | improvement |
| `find_indexed_cold` | 2.098 ms | 0.998 [0.991, 1.003] | 0.995 [0.988, 1.001] | - | 1.123 | no verified change |
| `within_bbox_cold` | 8.064 ms | 0.997 [0.993, 1.000] | 0.997 [0.994, 1.002] | - | 1.018 | no verified change |
| `sharded_find_indexed_cold` | 3.720 ms | 0.994 [0.991, 0.998] | 0.995 [0.991, 0.999] | - | 1.103 | improvement |
| `bulk_insert_1k` | 8.126 ms | 0.991 [0.986, 0.997] | 0.993 [0.987, 0.997] | - | 1.144 | improvement |
| `bulk_insert_10k` | 79.075 ms | 0.993 [0.990, 0.997] | 0.994 [0.990, 1.000] | - | 1.014 | no verified change |
| `bulk_insert_100k` | 871.888 ms | 0.999 [0.994, 1.001] | 0.996 [0.991, 0.999] | - | 1.001 | no verified change |
| `sharded_bulk_insert_10k` | 211.414 ms | 0.997 [0.995, 0.999] | 0.998 [0.994, 1.000] | - | 1.014 | no verified change |
| `find_all_10k` | 111.684 ms | 1.003 [1.001, 1.005] | 1.005 [1.003, 1.007] | 1.002 / 0.985 | 1.000 | finding |
| `filter_unindexed_10k` | 122.778 ms | 0.974 [0.971, 0.977] | 0.975 [0.971, 0.978] | 0.966 / 0.975 | 1.000 | improvement |
| `bulk_update_10k` | 57.742 ms | 0.988 [0.986, 0.991] | 0.988 [0.985, 0.990] | - | 1.004 | improvement |
| `bulk_delete_10k` | 48.933 ms | 0.977 [0.973, 0.979] | 0.975 [0.973, 0.977] | - | 1.004 | improvement |
| `buffer_insert_flush` | 85.408 ms | 0.955 [0.950, 0.959] | 0.955 [0.949, 0.963] | - | 1.034 | improvement |
| `compact_10k` | 66.881 ms | 0.997 [0.995, 1.001] | 0.996 [0.995, 0.999] | - | 1.018 | no verified change |
| `sharded_compact_10k` | 74.159 ms | 1.001 [0.996, 1.006] | 0.999 [0.996, 1.003] | - | 1.058 | memory verdict: the 64 KiB step (below) |
| `delete_autocompact_10k` | 142.821 ms | 0.983 [0.981, 0.985] | 0.983 [0.981, 0.985] | - | 1.004 | improvement |
| `create_field_index_10k` | 48.398 ms | 1.000 [0.998, 1.002] | 1.000 [0.999, 1.001] | - | 1.004 | no verified change |
| `rebuild_index_10k` | 45.487 ms | 1.000 [0.997, 1.003] | 1.000 [0.997, 1.002] | - | 1.032 | no verified change |
| `conc_writers_4` | 66.143 ms | 1.001 [0.959, 1.034] | 0.952 [0.899, 1.002] | - | 1.000 | no verified change |
| `conc_writers_8` | 125.965 ms | 0.991 [0.969, 1.012] | 0.998 [0.983, 1.017] | - | 1.000 | no verified change |
| `conc_readers_4` | 98.471 ms | 0.974 [0.938, 1.031] | 0.955 [0.921, 1.015] | - | 1.000 | no verified change |
| `conc_mixed_8` | 154.521 ms | 0.934 [0.884, 1.006] | 0.969 [0.909, 1.037] | - | 1.000 | no verified change |
| `m1_lookup_hit_warm` | 9.637 ms | 0.979 [0.976, 0.984] | 0.975 [0.968, 0.981] | 0.982 / 0.981 | 0.921 | improvement |
| `m1_lookup_miss_warm` | 4.074 ms | 0.950 [0.947, 0.952] | 0.948 [0.947, 0.952] | 0.950 / 0.950 | 0.946 | improvement |
| `m1_g_lookup_warm` | 11.837 ms | 0.951 [0.948, 0.954] | 0.952 [0.949, 0.956] | 0.952 / 0.975 | 0.981 | improvement |
| `m1_lookup_hit_cold` | 1.072 ms | 0.979 [0.969, 0.991] | 0.988 [0.982, 0.998] | - | 1.655 | improvement |
| `m1_lookup_miss_cold` | 0.761 ms | 0.975 [0.967, 0.981] | 0.981 [0.971, 0.988] | - | 1.262 | improvement |
| `m1_insert_warm` | 8.553 ms | 0.970 [0.942, 0.994] | 0.958 [0.940, 0.980] | 1.015 / 0.953 | 1.005 | improvement |
| `m10_lookup_hit_warm` | 13.342 ms | 0.989 [0.978, 0.999] | 0.988 [0.980, 0.994] | 1.016 / 0.986 | 0.998 | improvement |
| `m10_lookup_miss_warm` | 4.098 ms | 0.946 [0.943, 0.950] | 0.949 [0.947, 0.953] | 0.948 / 0.952 | 0.946 | improvement |
| `m10_g_lookup_warm` | 32.774 ms | 0.970 [0.966, 0.974] | 0.973 [0.969, 0.978] | 0.964 / 0.972 | 0.976 | improvement |
| `m10_lookup_hit_cold` | 1.163 ms | 0.990 [0.977, 1.000] | 0.987 [0.980, 0.999] | - | 1.438 | improvement |
| `m10_lookup_miss_cold` | 0.860 ms | 0.984 [0.972, 0.990] | 0.984 [0.974, 0.993] | - | 1.062 | improvement |
| `m10_insert_warm` | 8.903 ms | 0.971 [0.945, 0.987] | 0.956 [0.932, 0.978] | 0.963 / 0.878 | 1.002 | improvement |
| `m100_lookup_hit_warm` | 46.986 ms | 0.993 [0.990, 0.995] | 0.992 [0.990, 0.995] | 0.990 / 0.989 | 0.999 | improvement |
| `m100_lookup_miss_warm` | 4.127 ms | 0.949 [0.945, 0.953] | 0.948 [0.943, 0.953] | 0.953 / 0.941 | 0.946 | improvement |
| `m100_g_lookup_warm` | 91.886 ms | 0.984 [0.980, 0.989] | 0.985 [0.982, 0.988] | 0.982 / 0.984 | 0.998 | improvement |
| `m100_lookup_hit_cold` | 1.782 ms | 0.993 [0.982, 1.003] | 0.994 [0.988, 1.002] | - | 1.231 | no verified change |
| `m100_lookup_miss_cold` | 1.465 ms | 0.987 [0.976, 1.002] | 0.988 [0.981, 0.994] | - | 1.264 | no verified change |
| `m100_insert_warm` | 12.072 ms | 0.972 [0.932, 1.009] | 0.976 [0.959, 0.999] | 0.987 / 0.963 | 1.000 | no verified change |
| `m1000_lookup_hit_warm` | 113.702 ms | 1.000 [0.996, 1.003] | 1.000 [0.996, 1.002] | 1.008 / 1.008 | 0.999 | no verified change |
| `m1000_lookup_miss_warm` | 4.151 ms | 0.951 [0.945, 0.956] | 0.946 [0.942, 0.951] | 0.953 / 0.945 | 0.946 | improvement |
| `m1000_g_lookup_warm` | 468.432 ms | 0.996 [0.992, 0.997] | 0.997 [0.994, 0.999] | 0.997 / 1.000 | 1.000 | improvement |
| `m1000_lookup_hit_cold` | 7.769 ms | 1.013 [1.008, 1.020] | 1.000 [0.996, 1.004] | - | 1.024 | no verified change |
| `m1000_lookup_miss_cold` | 7.327 ms | 1.014 [1.007, 1.022] | 1.001 [0.996, 1.004] | - | 1.023 | no verified change |
| `m1000_insert_warm` | 38.900 ms | 0.996 [0.988, 1.004] | 0.991 [0.982, 0.997] | 0.938 / 0.971 | 1.000 | no verified change |

Workload names: `m{N}_*` is the shard matrix: N shards of 1000 keys (1000 × N − 100 records: the last shard leaves 100
slots for the insert workload), both fields indexed. Field `u` is unique;
field `g` has 32 × N values, each in every shard at 10 shards and in about 31 shards at 100 and 1000. `*_10k` is a database of 10,000 records. The definitions are in
`perf_gate.php`. `delete_autocompact_10k` deletes 4,000 of the 10,000 records with two equality filters and then
compacts.

**The memory verdict.** PHP gives each function a cache for its run time at its first call, from an area it grows
64 KiB at a time. Whether a workload's first calls need one more 64 KiB depends on how full that area is when the
workload starts, so on everything compiled before. Measured with the gate's own child process and 0–480
small functions compiled before the library, each count giving another fill (`build/evidence/V4.1/perf/refresh/arena-sharded_compact_10k.txt`):
`sharded_compact_10k` holds 1,144,016 bytes with 4.0.0 and 1,145,056 with 4.1.0 (+1,040, 0.09%) at 35 of 41 counts;
each library takes the 64 KiB step at the other 6, and 4.1.0 at the gate's own count among them. The gate's rule
(more than 5% and more than 64 KiB) counts the step whenever it falls there.

**The finding.** `find_all_10k` (every record of 10,000, three times) is 0.3–0.6 ms slower on 112 ms. It executes
0.03% fewer PHP instructions than 4.0.0 (counted with `phpdbg`).

**What the default settings pay for the features of 4.1.0.** The PHP instructions one operation executes (`phpdbg`,
the gate's own child process, a database of 10,000 records). The numbers don't depend on the machine or its load:

| Operation | 4.0.0 | 4.1.0 |
|---|---|---|
| Find by key | 885.0 | 800.0 |
| Insert one record | 1721.3 | 1566.3 |
| Update one record by key | 2061.3 | 2014.3 |
| Delete one record by key | 1886.0 | 1748.6 |

## 3. Ten million records

`tests/Performance/large.php` runs this workload: 10,000,000 records `{group, metric, tag, payload}`, inserted in
batches, then `createFieldIndex('group')`. `group` has 10,000 values and every value is in every shard. That is
the worst case for an indexed lookup, which has to visit every shard. It is run with 100 shards of 100,000 records
and with 1000 shards of 10,000.

- **Conditions:** the files are read once after the build, so the operating system's cache is warm.
- **Cold:** 40 new processes.
- **Warm:** 200 key lookups or updates, or 40 indexed queries, in a process that has already run one of the kind.
- **Memory:** `cacheMemoryLimit` is `'auto'` unless a row says otherwise.
- **Runs:** one library at a time, 4.1.0, 4.0.0, 4.0.0, 4.1.0; the table gives the mean of each library's two runs.

| | 4.1.0, 100 shards | 4.0.0, 100 shards | 4.1.0, 1000 shards | 4.0.0, 1000 shards |
|---|---|---|---|---|
| Bulk insert | 35.9 s | 36.3 s | 31.7 s | 32.0 s |
| `createFieldIndex('group')` | 35.3 s | 34.8 s | 38.6 s | 38.2 s |
| Peak memory of the build | 1514 MiB | 1514 MiB | 2278 MiB | 2276 MiB |
| Disk | 1157 MiB | 1157 MiB | 1280 MiB | 1280 MiB |
| Warm key lookup p50 / p95 | 0.064 / 3.52 ms | 0.066 / 3.40 ms | 0.536 / 0.555 ms | 0.536 / 0.553 ms |
| Warm indexed query, 1000 results, p50 / p95 / p99 | 12.6 / 13.1 / 40.2 ms | 12.9 / 13.1 / 40.3 ms | 21.9 / 77.0 / 294 ms | 22.4 / 77.1 / 294 ms |
| First indexed query of a process | 38 ms | 39 ms | 488 ms | 483 ms |
| Warm update by key p50 / p95 | 0.151 / 0.58 ms | 0.149 / 0.27 ms | 0.221 / 0.243 ms | 0.218 / 0.244 ms |
| Warm process peak | 220 MiB | 218 MiB | 1380 MiB | 1380 MiB |
| Cold key lookup p50 / p95 | 3.97 / 4.07 ms | 3.95 / 3.99 ms | 1.65 / 1.69 ms | 1.67 / 1.70 ms |
| Cold indexed query p50 / p95 | 376 / 390 ms | 377 / 378 ms | 570 / 574 ms | 568 / 577 ms |
| Indexed query, `cacheMemoryLimit` 384 MiB, p95 | 16.5 ms | 16.4 ms | 63.9 ms | 64.8 ms |
| Query process at `memory_limit=512M` | works, peak 212 MiB | works, peak 210 MiB | works, peak 246 MiB | works, peak 244 MiB |
| Query process at `memory_limit=128M` | works, peak 114 MiB | works, peak 112 MiB | works, peak 68 MiB | works, peak 68 MiB |

4.1.0 and 4.0.0 are level. A new process of 4.1.0 peaks 2–4 MiB higher (a cold key lookup 14 MiB against 12 and 10):
the larger library it compiles (OPERATIONS.md §10). The p95 of 200 warm updates on 100 shards differs twofold between
two runs of one library; with 2000 updates a run and the files in the operating system's cache, both libraries take a
median of 0.148 ms and their p95s lie in the same range.

**The release targets** for 10 million records:

| Target | Result |
|---|---|
| Bulk insert, warm key lookup, warm indexed query: no verified regression against 4.0.0 | Met: level (above) |
| Cold key lookup: p95 ≤ 100 ms | Met: 4.07 / 1.69 ms |
| Cold indexed query of 1000 results: p95 ≤ 500 ms | Met on 100 shards (390 ms). Not met on 1000 shards on this machine: 574 ms (4.0.0: 577 ms); in a Linux container on the same machine a new process takes 138–182 ms for it (§7) |
| 384 MiB cache: no reload loop of seconds | Met: 16.5 / 63.9 ms |
| Queries within a 512 MiB process | Met: peak 212 / 246 MiB |
| Queries at PHP's default `memory_limit` of 128M | Met: peak 114 / 68 MiB |

**The 1000-shard query holds data files** under the automatic cache limit (§4). That gives its median; the price is
a warm process peak of 1380 MiB, and the queries that load a file show as the p95 and p99. The same engine with holding
turned off had a median of 34.7 ms, p95 47.8 ms, p99 293 ms, at a peak of 380 MiB.

## 4. First use and later use

noneDB decodes an index into PHP arrays only once its use pays for the decoding. Until then it reads the index's
pages, or keeps its body as bytes. A single cold operation therefore stays cheap: a key lookup in a new process takes
1.7–4.0 ms over 10 million records (§3). Later operations take the decoded form. Where the work falls:

- **Key indexes** of a database with at most 16 segments: one of at most 64 KiB (about 5,000 keys) is decoded at its
  first use, except in the process's first operation; any other at the start of the database's next operation. About
  1.8 ms per 10,000 keys. In a larger database a segment's key index is decoded once its lookups pay for it.
- **A field index** of up to 64 KiB is read whole at its first use, except in the process's first operation. A
  larger one is read whole once it has been used at least twice and `c / 20` times (c: its values).
- **The global field index of a sharded database:** its filters answer. From its second operation, a command-line
  process on a database of at most a million records builds an exact map of values to shards instead, from the shards'
  field index files (one it already holds as it is, it doesn't read again). At a million records that query takes
  0.19–0.70 s more, once; later lookups are a map lookup. A larger database (reading every shard's file would take
  seconds) and a web request (the map couldn't repay itself before the request ends) get no map: the process holds the
  index's body from its second operation (that query: 1.4–25 ms at a million records, up to 443 ms for a value in every
  one of 1000 shards) and its filters answer from memory.
- **Data files of a database of more than 16 segments:** reading one record costs about what reading 128 KiB at once
  does, so a file in repeated use is read whole and held. It needs a process with a memory limit, and room under half of the
  cache limit (CONFIGURATION.md "The cache"). A process with no limit holds none.
- **Field indexes built later:** a writer that only writes loads no field index, except the index of a field that
  a `unique` rule checks. After a bulk load, the first
  query of a field builds the indexes of the shards that have none, from their data, and the field's global index.
  For a field of unique values over 100,000 records in 10 shards that took 0.52 s, once; the query after it 5 ms.
  `createFieldIndex()` after the load does it in advance.

Under PHP-FPM every request starts with empty caches (PHP clears a process's static memory at the end of each
request), so the cold numbers apply. A long-running worker reaches the warm ones.

## 5. noneDB and SQLite

`tests/Performance/sqlite_comparison.php`, SQLite 3.47.0, 5 runs per engine and size, each in its own process. Every
workload returned the same number of records and the same first record on all four engines.

- **Engines:**
  - **noneDB-indexed:** field indexes on `city`, `age` and `email`; from 10,000 records the database is sharded
    (its default `shardSize`).
  - **noneDB-scan:** the same indexes with `fieldIndexEnabled => false`: writes keep them, queries don't use them.
  - **SQLite-doc:** JSON documents with expression indexes on the same fields: the closest to what noneDB stores.
  - **SQLite-columns:** typed columns with B-tree indexes: an upper bound, not a document store.
- **Settings:** SQLite in WAL mode with `synchronous = OFF`, noneDB in performance mode.
- **Warm:** the calls a workload measures ran once unmeasured first.

Milliseconds per operation, median of the runs (insert_500 and update_300: all 500 and 300 calls together):

**10,000 records**

| Workload | noneDB-indexed | noneDB-scan | SQLite-doc | SQLite-columns |
|---|---|---|---|---|
| find by key | 0.039 | 0.039 | 0.007 | 0.010 |
| find, equality (2000 results) | 6.42 | 26.9 | 1.41 | 2.60 |
| find, unique value | 0.050 | 25.7 | 0.010 | 0.012 |
| range, 4 ages (800 results) | 3.61 | 35.3 | 0.727 | 1.30 |
| count with a filter | 6.43 | 26.0 | 0.163 | 0.105 |
| first() | 0.229 | 0.518 | 0.011 | 0.012 |
| exists() | 0.065 | 0.509 | 0.009 | 0.007 |
| where + sort + limit 10 | 8.94 | 30.3 | 2.65 | 1.59 |
| distinct (977 values) | 29.5 | 29.2 | 8.84 | 2.48 |
| sum with a filter | 7.11 | 26.8 | 1.97 | 0.729 |
| join, limit 50 | 1.69 | 4.91 | 0.119 | 0.082 |
| 500 single inserts | 188 | 192 | 11.8 | 11.3 |
| 300 single updates | 51.1 | 49.0 | 7.10 | 2.20 |

**1,000 and 100,000 records** (medians)

| Workload | noneDB-indexed 1k | SQLite-doc 1k | noneDB-indexed 100k | SQLite-doc 100k |
|---|---|---|---|---|
| find by key | 0.038 | 0.007 | 0.040 | 0.007 |
| find, equality | 0.658 | 0.151 | 62.6 | 20.5 |
| find, unique value | 0.043 | 0.010 | 0.048 | 0.010 |
| range | 0.391 | 0.084 | 35.1 | 14.3 |
| where + sort + limit 10 | 0.958 | 0.279 | 85.9 | 27.9 |
| 500 single inserts | 51.5 | 11.3 | 181 | 15.6 |
| 300 single updates | 36.5 | 6.78 | 37.0 | 13.0 |

SQLite is a C library with B-trees and prepared statements:
- A key lookup takes 0.007–0.010 ms against noneDB's 0.038–0.040 ms.
- Queries that return or count many records are 2.5–42 times faster in SQLite-doc (up to 66 times with typed columns),
  because noneDB decodes every record it reads in PHP.
- Single writes are 3–16 times faster in SQLite-doc (up to 23 times with typed columns).

noneDB needs no extension. It stores plain JSON lines, which a crash can only cut at the end, and it runs where
`pdo_sqlite` isn't available. For heavy querying of large data, SQLite is the better tool.

## 6. Durable mode

`durability => 'durable'` is supported on Linux only: every write waits for its data, and for its directory when
it created or renamed a file, to reach the device (DURABILITY.md). Its cost is the device's sync latency per write.
That is a property of the disk and its cache, from tens of microseconds on an SSD with power-loss protection to
milliseconds elsewhere. PHP can't flush the drive cache on macOS, so durable mode isn't measured there. Performance mode, which every number of this document uses, issues no sync on the write path.

Measured on Linux (`tests/Performance/durability_cost.php`): PHP 8.5 in a Docker container on the machine of this
document, a database of 10,000 records, not sharded, 300 runs of each single operation. The container's virtual disk
syncs in about 0.35 ms, some syncs take over a millisecond (the p95); a real device gives its own number.

| Operation | performance, median | durable, median | Syncs (file + directory) |
|---|---|---|---|
| Insert one record | 0.017 ms | 0.356 ms | 1 + 0 |
| Insert 100 records | 0.068 ms | 0.505 ms | 1 + 0 |
| Update one record by key | 0.023 ms | 0.363 ms | 1 + 0 |
| Delete one record by key | 0.021 ms | 0.353 ms | 1 + 0 |
| Create a database | 0.340 ms | 5.71 ms | 5 + 8 |
| Compact 10,000 records (one run) | 17.6 ms | 13.9 ms | 2 + 1 |

A batch costs one sync, whatever its size. A data file's replacement is synced in both modes, so `compact()` makes
the same syncs in each; the two times of the table are one run each.

## 7. Known limits

- **Memory and tail of a warm query over 1000 shards** (§3): a process under the automatic cache limit holds data files, and
  peaks at 1380 MiB. The queries that load a file are its p95 and p99, 77 and 294 ms (its median 21.9 ms).
  `cacheMemoryLimit` bounds it: at 384 MiB the peak is 334 MiB and the median 62 ms.
- **The cold indexed query over 1000 shards** misses its target of 500 ms on this machine (§3: p95 574 ms, 4.0.0 alike).
- **The first query on a cold file cache:** a process whose files are not in the operating system's cache reads them from
  disk. At 1000 shards the first indexed query of a process took 368–583 ms (median 403) with the kernel's cache
  emptied before each, 138–182 ms (median 145) with it warm (a Linux container, PHP 8.4). The queries after it are the
  warm ones.
- **Close to `memory_limit`** (CONFIGURATION.md "Memory of operations over many segments"): an operation over large shards
  fills what the automatic cache limit leaves. On 10 million records in shards of 100,000 at `memory_limit=128M`, an
  unindexed `find()` peaks at 86 MiB, a sum at 88 MiB and `createFieldIndex()` at 101 MiB. They finish; a script that
  holds much besides needs more memory or a smaller `cacheMemoryLimit`. One segment of 300,000 records with a different
  value each needs more for `checkIntegrity()`: it peaks at 118 MiB without a limit and runs out of memory at 128M.
- **The exact map in a short command-line script** (§4): a script that runs two or more indexed queries on a sharded
  database of up to a million records pays for the map once, 0.19–0.70 s. Without a `memory_limit` the map saves
  7–24 µs a lookup (50–110 µs for a value in every shard) and repays itself after 5,000–80,000 lookups; at 128M its
  bound keeps it out for unique values, and where it is built it repays itself after 21,000–41,000 lookups, or never
  for a value in every shard (one million records, 100 and 1000 shards, against the same engine with the map
  turned off: `build/evidence/V4.1/perf/refresh/hotmap-ab.md`). Long-running workers get there; a short script
  doesn't.
- **A writer behind readers that never stop:** locks are polled with `flock`, there is no queue, so readers that always
  overlap can keep a writer out until its `lockTimeout` ends in `LOCK_FAILED`. In the soak (two readers that never pause, one writer of updates, `lockTimeout` 30 s, an hour each) the writer lost 89 of 7,575 updates to `LOCK_FAILED` on 2,000,000 records with a 16 MiB cache, and 80 of 76,804 on 1,800,000 records with 64 MiB. A writer under such a load retries
  `LOCK_FAILED`; `getMetrics()` counts them in `locks.timeouts`. `writerPriority` (CONFIGURATION.md, off by default)
  gives a waiting writer a turnstile that stops new readers, for two more `flock()` calls per operation (§9).
- **The gate's finding and memory verdict** (§2).
- **Field indexes built at first use after a bulk load** (§4).
- **A cache limit below the working set** makes queries load indexes again. `getMetrics()` shows it as evictions
  and misses that grow with every operation; size `cacheMemoryLimit` as CONFIGURATION.md "The cache" describes.

## 8. Running the measurements

Every script uses its own temporary directory and key; none of them touches your databases.

<!-- doctest: skip -->
```bash
# The performance gate: A/B against another noneDB.php (here the released 4.0.0), about 24 minutes per run; a
# regression only when two independent runs show it
git show v4.0.0:noneDB.php > noneDB-4.0.0.php
php tests/Performance/perf_gate.php run --baseline=noneDB-4.0.0.php --candidate=noneDB.php --out=run1.json --md=run1.md
php tests/Performance/perf_gate.php run --baseline=noneDB-4.0.0.php --candidate=noneDB.php --out=run2.json --md=run2.md
php tests/Performance/perf_gate.php verify run1.json run2.json

# Large databases (10M records, one library per run; --purge empties the macOS file cache first)
php tests/Performance/large.php run --lib=noneDB.php --out=large --total=10000000 --shard-sizes=100000,10000

# noneDB and SQLite (needs pdo_sqlite)
php tests/Performance/sqlite_comparison.php 1000,10000,100000 --runs=5 --markdown

# Single operations, operators, spatial queries, dataset sizes
php tests/Performance/operation_benchmark.php
php tests/Performance/operator_benchmark.php
php tests/Performance/spatial_benchmark.php
php tests/Performance/performance_benchmark.php 100,1000,10000

# The cost of durable mode (Linux only)
php tests/Performance/durability_cost.php

# bulkWrite() and transaction(): medians and syncs per call (durable mode on Linux only)
php tests/Performance/transaction_benchmark.php --modes=performance,durable

# Soak: hours of work by several processes under random SIGKILL, checked by a process of its own
php tools/soak.php run --out=DIR --hours=N
```

## 9. The costs of the features of 4.1.0

**`bulkWrite()` and `transaction()`** (`transaction_benchmark.php`, a database of 2,400 records in one file, PHP 8.4
on Linux in a Docker container, medians of 30 calls, 3 for the rows of 1,200; macOS has no sync that reaches the
drive, §6):

| Case | performance | durable | Syncs in durable mode (files + directories) |
|---|---|---|---|
| One update | 0.024 ms | 0.359 ms | 1 + 0 |
| `bulkWrite()` of 1 update | 0.029 ms | 0.759 ms | 3 + 0 |
| `transaction()` of 1 update | 0.038 ms | 0.736 ms | 3 + 0 |
| 100 single updates | 2.45 ms | 47.4 ms | 100 + 0 |
| `bulkWrite()` of 100 updates | 1.48 ms | 2.60 ms | 3 + 0 |
| `transaction()` of 100 updates | 1.59 ms | 2.73 ms | 3 + 0 |
| 1,200 single updates | 29.4 ms | 271 ms | 1,200 + 0 |
| `bulkWrite()` of 1,200 updates | 17.2 ms | 17.3 ms | 3 + 0 |
| `transaction()` of 1,200 updates | 18.3 ms | 19.0 ms | 3 + 0 |
| `transaction()` over two databases (2 updates, 1 insert) | 0.120 ms | 1.71 ms | 7 + 1 |
| `transaction()` that only reads (one find by key) | 0.016 ms | 0.017 ms | 0 + 0 |

- In performance mode the journal of a crash-atomic call costs a few microseconds: 5 µs for a `bulkWrite()` of one
  entry, 14 µs for a `transaction()`, against the single update. Many entries in one call are faster than single
  calls: they share one lock.
- In durable mode one database takes `2F + 1` syncs (F: the data files written), several take `N + 2F + 2`
  (DURABILITY.md §3.1), whatever the number of entries. In one data file a call syncs 3 times: one entry costs 3
  syncs where the single call costs 1, and from 4 entries on one call syncs less than single calls.
- In the sharded layout each insert or delete in the call also replaces `shards.json` durably (DURABILITY.md §3.1): a
  `bulkWrite()` of 100 inserts took 51.6 ms (103 + 100 syncs) where one `insert()` of the same 100 records took 1.09 ms.

**`writerPriority`** (§7): one process alone, a database of 10,000 records in one file, the setting off and on in
turns, 4 rounds (macOS, PHP 8.4, medians of 20,000 finds and 2,000 updates per process; the first process, which made
the database, left out):

| Operation | off | on |
|---|---|---|
| Find by key | 33.6 µs | 41.0 µs (+7.4 µs, +22%) |
| Update by key | 40.3 µs | 47.8 µs (+7.5 µs, +19%) |

The turnstile costs the same few microseconds for every operation, so the share is smaller for operations that do
more. Off (the default) nothing of it runs.

**A sorted `cursor()`** (QUERY.md "Cursors"): 1,000,000 records `{name, score, city}` in 100 shards, `sort('score',
'desc')` through `cursor(1000)`. At `memory_limit=128M` every record came in order, peak 75 MiB, 33 s; with 2G
21 s at a peak of 309 MiB. `sort()->limit(50)->get()` took 3.1 s at 128M. `sort()->get()` returns every record,
so it needs the memory of its answer: it ran out of memory at 128M. Most of the cursor's time is reading each record
again by key in its batch.
