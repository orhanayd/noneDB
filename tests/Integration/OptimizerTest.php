<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * What the engine answers is the same with and without opcache's optimizer. The optimizer rewrites code where it
 * knows the types, and it takes `$float + 0.0` for `$float`, which is not the same for -0.0. The engine made -0.0
 * and 0.0 one value by that addition, so in a process with opcache (the usual setup of a web SAPI) they were two:
 * `distinct()` and groups listed both, and a find of 0.0 through a field index missed the record that holds -0.0
 * (in the released 4.0.0 too). The documents: docs/QUERY.md "`-0.0` and `0.0` are one" (distinct, groups), and
 * every value of a filter is compared with `===`, for which they are equal.
 *
 * The statements run in a child process with opcache on. Where PHP has no opcache the tests are skipped.
 */
class OptimizerTest extends RegressionTestCase
{
    /** Run a script body (the test build is loaded) with opcache on; its output */
    private function underOpcache(string $body): string
    {
        $flags = $this->opcacheFlags();
        if ($flags === []) {
            $this->markTestSkipped('this PHP has no opcache');
        }
        $process = proc_open(array_merge([PHP_BINARY], $flags, [$this->childScript($body)]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($process);
        $this->assertSame('', trim((string)$err), 'the child process wrote no error');
        return trim((string)$out);
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function negativeZeroAndZeroAreOneValueUnderOpcache(array $config): void
    {
        $answer = json_decode($this->underOpcache('$db = ' . $this->childDb($config) . ';
            $on = (bool)(opcache_get_status(false)["opcache_enabled"] ?? false);
            $db->insert("z", [["v" => -0.0, "n" => 1], ["v" => 0.0, "n" => 2], ["v" => 5.5, "n" => 3], ["v" => 0, "n" => 4]]);
            $scan = array_column($db->find("z", ["v" => 0.0]), "n");
            $distinct = $db->distinct("z", "v");
            $groups = $db->query("z")->groupBy("v")->aggregate(["n" => "count"]);
            $db->createFieldIndex("z", "v");
            $indexed = [array_column($db->find("z", ["v" => 0.0]), "n"), array_column($db->find("z", ["v" => -0.0]), "n"),
                $db->getKeysFromFieldIndex("z", "v", -0.0), array_column($db->query("z")->where(["v" => ["\$in" => [0.0]]])->get(), "n")];
            echo json_encode([$on, $scan, count($distinct), array_column($groups, "n"), $indexed]);'), true);
        $this->assertIsArray($answer);
        [$on, $scan, $distinct, $groups, $indexed] = $answer;
        $this->assertTrue($on, 'precondition: opcache is on in the child process');
        $this->assertSame([1, 2], $scan, 'a find of 0.0 by a scan: -0.0 === 0.0');
        $this->assertSame(3, $distinct, 'distinct(): the float zero once, 5.5, and the int 0 (QUERY.md: types are told apart)');
        $this->assertSame([2, 1, 1], $groups, 'groups: both float zeros in one, then 5.5, then the int 0');
        $this->assertSame([[1, 2], [1, 2], [0, 1], [1, 2]], $indexed, 'through the field index: find 0.0, find -0.0, the keys of -0.0, $in');
    }

    public static function layouts(): array
    {
        return ['single' => [['shardingEnabled' => false]], 'sharded' => [['shardingEnabled' => true, 'shardSize' => 2]]];
    }
}
