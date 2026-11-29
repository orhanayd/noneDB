<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * `setRules()` and `checkIntegrity()` look for the records that break a unique rule by comparing the values of the
 * field a share at a time (by a hash of the value), so that the values held at once stay within the cache limit:
 * each share is one pass over the records. A share is never smaller than the values of one batch of records
 * (`RecordIO::BATCH`, 10 000: that many records are decoded at once whatever the limit is), so a database whose
 * records fit a batch is read once, however small the limit.
 *
 * Found by ProcessesFuzzTest (2026-11-27): with `cacheMemoryLimit` 1 a share was a fraction of one value, and
 * `setRules()` read a database of 80 records twenty-five thousand times (fifty seconds).
 *
 * The passes are counted by the reads of segments (test build: `segmentReads`: a shard of ten records is one read, a
 * file of 20 050 records three, a batch each); what the check finds is compared with the records the test wrote.
 */
class UniqueCheckTest extends RegressionTestCase
{
    /** The segment reads of the check for the rule "u is unique" alone, and what it finds */
    private function check(\noneDB $db, string $name): array
    {
        $before = Testing::get('segmentReads');
        $found = Testing::call($db, 'withLock', $name, true, function () use ($db, $name) {
            return Testing::call($db, 'violations', $name, ['u']);
        }, 'read');
        return [Testing::get('segmentReads') - $before, $found];
    }

    /** @test Three shards, 25 records: one pass, with no limit and with the smallest */
    public function aDatabaseThatFitsABatchIsReadOnceHoweverSmallTheLimit(): void
    {
        foreach (['no limit' => 0, 'the smallest limit' => 1] as $what => $limit) {
            $name = $limit === 0 ? 'free' : 'tight';
            $db = $this->db(['shardingEnabled' => true, 'shardSize' => 10, 'cacheMemoryLimit' => $limit]);
            $this->assertSame(25, $db->insert($name, array_map(function ($i) {
                return ['uid' => $i, 'u' => "u$i"];
            }, range(0, 24)))['n']);
            $this->assertSame([3, null], $this->check($db, $name), "$what: every shard once, nothing found");
            $this->assertSame(['ok' => true], $db->setRules($name, ['unique' => ['u']]), $what);
            $report = $db->checkIntegrity($name);
            $this->assertSame([true, []], [$report['ok'], $report['rules']['violations']], $what);
            // ... and the rule is no weaker for it: a value two records hold is found
            $this->assertSame(['ok' => true], $db->setRules($name, []), $what);
            $this->assertSame(['n' => 1, 'keys' => [25]], $db->insert($name, ['uid' => 25, 'u' => 'u3']), $what);
            $refusal = ['error' => "unique: 'u' holds a value more than once, or a value that isn't a scalar", 'violations' => 1, 'keys' => [25]];
            $this->assertSame([3, $refusal], $this->check($db, $name), $what);
            $this->assertSame(['ok' => false] + $refusal, $db->setRules($name, ['unique' => ['u']]), $what);
        }
    }

    /**
     * @test More values than a batch under the smallest limit: a share is the values of a batch, so 20 050 records are
     * compared in three passes; a value held twice is found wherever its two records are (both are in one share:
     * the share is chosen by the value), and so is a value that is no scalar
     * @runInSeparateProcess
     */
    public function moreValuesThanABatchAreComparedAShareAtATime(): void
    {
        $db = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 1]);
        for ($from = 0; $from < 20050; $from += 5000) {
            $db->insert('big', array_map(function ($i) {
                return ['uid' => $i, 'u' => "u$i"];
            }, range($from, min(20050, $from + 5000) - 1)));
        }
        $this->assertSame(20050, $db->count('big'));
        // One file of 20 050 records is read in three batches; three shares of values: three passes
        $this->assertSame([3 * 3, null], $this->check($db, 'big'));
        // Key 20050 holds the value of key 7, key 20051 a list: both break the rule
        $this->assertSame(['n' => 2, 'keys' => [20050, 20051]], $db->insert('big', [['uid' => 20050, 'u' => 'u7'], ['uid' => 20051, 'u' => ['a', 'b']]]));
        $refusal = ['error' => "unique: 'u' holds a value more than once, or a value that isn't a scalar", 'violations' => 2, 'keys' => [20050, 20051]];
        $this->assertSame([3 * 3, $refusal], $this->check($db, 'big'));
        $this->assertSame(['ok' => false] + $refusal, $db->setRules('big', ['unique' => ['u']]));
        // with no limit there is one share
        $free = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        $this->assertSame([3, $refusal], $this->check($free, 'big'));
        // and a limit with room for the values of more than a batch (320 bytes a value: half of the limit for the
        // 160 bytes it takes) gives shares of that many: 15 000 values a share, two shares for 20 052 records
        $roomy = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 15000 * 320]);
        $this->assertSame([2 * 3, $refusal], $this->check($roomy, 'big'));
    }
}
