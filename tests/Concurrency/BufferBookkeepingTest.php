<?php

namespace noneDB\Tests\Concurrency;

use noneDB\Tests\RegressionTestCase;

/**
 * What a process remembers of a write buffer (where its last append ended, how many records a size stood for) holds
 * only while no other process wrote the database: the lock generation another process moves drops both.
 */
class BufferBookkeepingTest extends RegressionTestCase
{
    private const CONFIG = ['bufferEnabled' => true, 'shardingEnabled' => false];

    /** Run $body in a process that is killed at its end: what it buffered stays in the buffer */
    private function killed(string $body): string
    {
        $script = $this->childScript('$db = ' . $this->childDb(self::CONFIG) . ';' . $body . ' flush(); posix_kill(getmypid(), SIGKILL);');
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($proc);
        return $out;
    }

    /**
     * @test getBufferInfo() counts the buffered records once and remembers the count with the file's size. A buffer
     * another process flushed and began again may have that very size with another number of records: the count is
     * taken again.
     */
    public function theCountOfABufferAnotherProcessBeganAgainIsTakenAgain(): void
    {
        if (!function_exists('proc_open') || !function_exists('posix_kill')) {
            $this->markTestSkipped('needs proc_open and POSIX signals');
        }
        $this->assertSame('', $this->killed('$db->insert("bk", ["v" => "aaaa"]); $db->insert("bk", ["v" => "bbbb"]);'));
        $db = $this->db(self::CONFIG);
        $buffer = $this->dbPath('bk', 'buffer');
        $two = $db->getBufferInfo('bk')['buffers']['main'];
        $this->assertSame(['exists' => true, 'size' => filesize($buffer), 'records' => 2], $two);

        // Another process: its read flushes the two records, then it buffers one whose line is as long as both were
        $long = str_repeat('c', intdiv($two['size'], 2) + 4);
        $this->assertSame('["aaaa","bbbb"]', $this->killed('echo json_encode(array_column($db->find("bk", 0), "v")); $db->insert("bk", ["v" => ' . var_export($long, true) . ']);'));
        clearstatcache();
        $this->assertSame($two['size'], filesize($buffer), 'the new buffer is as long as the old one was');
        $this->assertSame(1, substr_count((string)file_get_contents($buffer), "\n"));

        $this->assertSame(['exists' => true, 'size' => $two['size'], 'records' => 1], $db->getBufferInfo('bk')['buffers']['main']);
        $this->assertSame(1, $db->getMetrics('bk')['database']['bufferedRecords']);
        $this->assertSame(['aaaa', 'bbbb', $long], array_column($db->find('bk', 0), 'v'));
    }
}
