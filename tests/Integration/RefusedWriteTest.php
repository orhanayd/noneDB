<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * A refused write is an answer, not a failure: "a refused write changes nothing and answers its `error`"
 * (docs/API.md). When the refusal comes after records were written (the fifth record of an update can't take the
 * change, a later entry of a bulkWrite() is refused), what was written is undone in the process. The database is
 * then as it was, for every observer: the state record names no shard to recover, `checkIntegrity()` and
 * `getMetrics()` report no recovery due ("a crashed writer's journal", docs/OPERATIONS.md §2 and §3), and the next
 * session does not run one.
 *
 * Found by ProcessesFuzzTest (2026-11-27): in a sharded database the undone write left the shards it had touched
 * noted in the state record. A check right after the refusal said `ok` false with `pendingRecovery`, and the next
 * read of any process ran a recovery (which replaced `getDurability()['lastOperation']`).
 *
 * A write that fails (an error of the disk, a bug) is another matter: it leaves the note, and the next session
 * recovers (the last test).
 */
class RefusedWriteTest extends RegressionTestCase
{
    private const CONFIG = ['shardingEnabled' => true, 'shardSize' => 10];

    /** 25 records over three shards; record 20 holds a text where the others hold a number */
    private function filled(string $name): \noneDB
    {
        $db = $this->db(self::CONFIG);
        $this->assertSame(25, $db->insert($name, array_map(function ($i) {
            return ['uid' => $i, 'g' => $i % 4, 'u' => "u$i", 'n' => $i === 20 ? 'text' : $i];
        }, range(0, 24)))['n']);
        return $db;
    }

    private function expected(): array
    {
        return array_map(function ($i) {
            return ['uid' => $i, 'g' => $i % 4, 'u' => "u$i", 'n' => $i === 20 ? 'text' : $i, 'key' => $i];
        }, range(0, 24));
    }

    /** Nothing says that a recovery is due, and none is run by what comes next */
    private function assertNoTrace(\noneDB $db, string $name, string $op, string $what): void
    {
        $this->assertSame([], $this->lockState($name)['flags'], "$what: the state record names nothing to recover");
        $report = $db->checkIntegrity($name);
        $this->assertSame([true, false], [$report['ok'], $report['pendingRecovery']], "$what: checkIntegrity()");
        $this->assertFalse($db->getMetrics($name)['database']['state']['recoveryPending'], "$what: getMetrics()");
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame([$op, 'rolled_back'], [$last['op'], $last['outcome']], "$what: the refused write is the last operation");
        // The next sessions, here and in another process: reads, and nothing to put in order
        $generation = $this->lockState($name)['gen'];
        $this->assertSame($this->expected(), $db->find($name, 0), "$what: the records are as they were");
        $other = json_decode($this->runChild('$db = ' . $this->childDb(self::CONFIG) . ';
            echo json_encode([$db->count(' . var_export($name, true) . '), $db->getDurability()["lastOperation"]]);'), true);
        $this->assertSame([25, null], $other, "$what: another process reads and writes nothing");
        $this->assertSame($generation, $this->lockState($name)['gen'], "$what: no session after it wrote the database");
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame([$op, 'rolled_back'], [$last['op'], $last['outcome']], "$what: no recovery ran after it");
        $this->assertSame([], array_column($db->getRecoveryLog($name), 'action'), "$what: nothing was recovered");
    }

    /** @test The fifth of the records an update matches can't take the change: the four written before it are undone */
    public function anUpdateRefusedAfterItWroteRecordsLeavesNoRecoveryDue(): void
    {
        $db = $this->filled('up');
        // g 0: the keys 0, 4, 8 (shard 0), 12, 16 (shard 1), 20 (shard 2: the text), 24
        $answer = $db->update('up', [['g' => 0], ['inc' => ['n' => 1]]]);
        $this->assertSame(0, $answer['n']);
        $this->assertStringContainsString('is not a number', $answer['error']);
        $this->assertNoTrace($db, 'up', 'update', 'a refused update');
        // ... and the database takes the same change where it can be made
        $this->assertSame(['n' => 6], $db->update('up', [['g' => 1], ['inc' => ['n' => 1]]]));
        $this->assertSame([], $this->lockState('up')['flags']);
        $this->assertTrue($db->checkIntegrity('up')['ok']);
    }

    /** @test A bulkWrite() whose second entry is refused, after its first one began a new shard */
    public function aBulkWriteRefusedAfterItWroteRecordsLeavesNoRecoveryDue(): void
    {
        $db = $this->filled('bulk');
        $answer = $db->bulkWrite('bulk', [
            ['insert', array_map(function ($i) {
                return ['uid' => $i, 'g' => 9, 'u' => "u$i", 'n' => $i];
            }, range(25, 34))], // fills shard 2, begins shard 3
            ['update', ['uid' => 20], ['inc' => ['n' => 1]]],
        ]);
        $this->assertSame([[], 1], [$answer['results'], $answer['op']]);
        $this->assertStringContainsString('is not a number', $answer['error']);
        $this->assertNoTrace($db, 'bulk', 'bulkWrite', 'a refused bulkWrite');
        // the keys of the undone insert stay unused in a sharded database (docs/API.md "Keys")
        $this->assertSame(['n' => 1, 'keys' => [35]], $db->insert('bulk', ['uid' => 99, 'g' => 9, 'u' => 'u99', 'n' => 99]));
        $this->assertTrue($db->checkIntegrity('bulk')['ok']);
    }

    /** @test A write that fails is not an answer: what it had noted stays, and the next session recovers */
    public function aWriteThatFailsStillLeavesTheRecoveryToTheNextSession(): void
    {
        $db = $this->filled('fail');
        $appends = 0;
        $this->setFaultHook(function ($point) use (&$appends) {
            if ($point === 'append:after' && ++$appends === 2) {
                throw new \RuntimeException('the disk gave up');
            }
        });
        try {
            $db->update('fail', [['g' => 1], ['inc' => ['n' => 1]]]); // the keys 1, 5, 9 (shard 0), 13, 17 (shard 1), 21
            $this->fail('the failure reaches the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('the disk gave up', $e->getMessage());
        }
        $this->setFaultHook(null);
        $this->assertNotSame([], $this->lockState('fail')['flags'], 'the shards it wrote stay noted');
        $report = $db->checkIntegrity('fail');
        $this->assertSame([false, true], [$report['ok'], $report['pendingRecovery']]);
        $this->assertSame($this->expected(), $db->find('fail', 0), 'the next read recovers, and nothing of the failed write is there');
        $this->assertSame([], $this->lockState('fail')['flags']);
        $this->assertSame('recovery', $db->getDurability()['lastOperation']['op']);
        $this->assertTrue($db->checkIntegrity('fail')['ok']);
    }

    /**
     * @test The undo of a refused write counts the shards again. When that can't be written, the refusal is still
     * the answer, and what the write had noted stays for the next session, which counts again
     */
    public function aRefusalWhoseCountersCouldNotBeWrittenLeavesTheRecovery(): void
    {
        $db = $this->filled('count');
        $this->setFaultHook(function ($point, $context) {
            if ($point === 'atomic:renaming' && basename($context['path']) === 'shards.json') {
                throw new \RuntimeException('no room for the shard list');
            }
        });
        $answer = $db->update('count', [['g' => 0], ['inc' => ['n' => 1]]]);
        $this->setFaultHook(null);
        $this->assertSame(0, $answer['n']);
        $this->assertStringContainsString('is not a number', $answer['error']);
        $this->assertNotSame([], $this->lockState('count')['flags'], 'the shards it wrote stay noted');
        $this->assertTrue($db->checkIntegrity('count')['pendingRecovery']);
        $this->assertSame($this->expected(), $db->find('count', 0), 'the next read recovers');
        $this->assertSame([], $this->lockState('count')['flags']);
        $info = $db->getShardInfo('count');
        $this->assertSame([25, 0, 25], [$info['totalRecords'], $info['deletedCount'], $info['nextKey']]);
        $this->assertTrue($db->checkIntegrity('count')['ok']);
    }
}
