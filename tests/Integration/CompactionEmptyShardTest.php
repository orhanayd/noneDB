<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * A shard can be listed and hold no line: an insert that began it was rolled back. `compact()` keeps the highest key
 * a segment ever used by a tombstone when the record of that key is gone (STORAGE_FORMAT.md §6.1); a segment that
 * never used a key has none to keep.
 *
 * Found by an independent review of the engine (2026-11-27): for such a shard the compaction wrote a tombstone of
 * the last key of the shard before it, a line that is none of this shard's. `checkIntegrity()` then reported a bad
 * line, and every later compaction moved the line to quarantine and wrote it again.
 */
class CompactionEmptyShardTest extends RegressionTestCase
{
    /** @test */
    public function aListedShardWithoutALineStaysEmptyThroughCompaction(): void
    {
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 10]);
        $rows = function (int $from, int $to): array {
            return array_map(function ($i) {
                return ['i' => $i, 'city' => 'c' . ($i % 3)];
            }, range($from, $to));
        };
        $this->assertSame(15, $db->insert('s', $rows(0, 14))['n']); // shard 0 full, shard 1 holds the keys 10 … 14
        // Ten more would fill shard 1 and begin shard 2; the second entry is refused (inc of a text), so all is undone
        $refused = $db->bulkWrite('s', [['insert', $rows(15, 24)], ['update', ['i' => 0], ['inc' => ['city' => 1]]]]);
        $this->assertSame([[], 1], [$refused['results'], $refused['op']]);
        $this->assertArrayHasKey('error', $refused);
        $this->assertSame(15, $db->count('s'));
        $listed = array_column(json_decode((string)file_get_contents($this->dbPath('s', 'shards')), true)['shards'], 'count', 'id');
        $this->assertSame([0 => 10, 1 => 5, 2 => 0], $listed, 'shard 2 is listed and empty');
        $this->assertTrue($db->checkIntegrity('s')['ok']);

        foreach (['the first compaction', 'the second'] as $which) {
            $this->assertTrue($db->compact('s')['success'], $which);
            clearstatcache();
            $file = $this->dbPath('s', 'data', 2);
            $this->assertSame('', is_file($file) ? (string)file_get_contents($file) : '', "$which: no line in a shard that never held one");
            $report = $db->checkIntegrity('s');
            $this->assertSame([true, []], [$report['ok'], $report['badLines']], $which);
            $this->assertSame([], $report['quarantineFiles'], "$which: nothing was moved to quarantine");
            $this->assertNotContains('drop-line', array_column($db->getRecoveryLog('s'), 'action'), $which);
        }
        $this->assertSame(range(0, 14), array_column($db->find('s', 0), 'i'));
        // the keys of the insert that was undone stay unused in a sharded database (docs/API.md "Keys")
        $this->assertSame(['n' => 1, 'keys' => [25]], $db->insert('s', ['i' => 99, 'city' => 'x']));
        \noneDB::clearStaticCache();
        $this->assertSame(16, $this->db(['shardingEnabled' => true, 'shardSize' => 10])->count('s'));
    }
}
