<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\noneDBTestCase;

/**
 * The memory PHP needs to load noneDB.php itself, the artifact users run (docs/OPERATIONS.md "Memory to load the
 * library"): without opcache, PHP holds the source and its syntax tree while it compiles the file. The bounds are the
 * document's: the load peaks at less than 11 MiB over what the process held before, and a memory_limit of 12M runs
 * the library and a small query (10 000 records in shards of 100, a find by a field and a sum). Each measurement is a
 * child process of its own (a fresh peak), opcache off.
 */
class LoadMemoryTest extends noneDBTestCase
{
    /** docs/OPERATIONS.md: loading takes less than this over what the process held before */
    private const LOAD_PEAK = 11 * 1048576;
    /** docs/OPERATIONS.md: the smallest memory_limit the library and a small query run in */
    private const MINIMUM_LIMIT = '12M';

    protected function setUp(): void
    {
        parent::setUp();
        if (extension_loaded('xdebug') || extension_loaded('pcov')) {
            $this->markTestSkipped('a coverage extension changes what PHP holds');
        }
    }

    /** [exit code, output] of a child PHP process without opcache at a memory_limit */
    private function child(string $limit, string $code, array $args): array
    {
        $script = $this->testDbDir . 'load_memory_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($script, "<?php\n" . $code);
        $process = proc_open(array_merge([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', "memory_limit=$limit", $script], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        unlink($script);
        return [$status, $output];
    }

    private static function artifact(): string
    {
        return dirname(__DIR__, 2) . '/noneDB.php';
    }

    /** @test loading noneDB.php peaks under the documented bound and fits the documented memory_limit */
    public function theLibraryLoadsWithinTheDocumentedMemory(): void
    {
        [$status, $output] = $this->child(self::MINIMUM_LIMIT, '$before = memory_get_usage();
require $argv[1];
echo json_encode(["peak" => memory_get_peak_usage() - $before, "classes" => class_exists("noneDBQuery", false)]);', [self::artifact()]);
        $this->assertSame(0, $status, $output);
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);
        $this->assertTrue($result['classes']);
        $this->assertLessThan(self::LOAD_PEAK, $result['peak'], sprintf('load peak %.2f MiB', $result['peak'] / 1048576));
    }

    /**
     * @test the small query of the documents at the documented memory_limit: 10 000 records ("number" i, "tag"
     * "group" . (i % 100)) in shards of 100; "group5" has the 100 numbers i ≡ 5 (mod 100), and the numbers from
     * 5000 to 9999 sum to (5000 + 9999) × 5000 / 2 = 37 497 500
     */
    public function aSmallQueryRunsAtTheDocumentedMemoryLimit(): void
    {
        $dir = $this->testDbDir . 'load_memory/';
        mkdir($dir);
        $open = '$db = new noneDB(["secretKey" => str_repeat("4", 64), "dbDir" => $argv[2], "shardSize" => 100, "cacheMemoryLimit" => 16 * 1024 * 1024]);';
        [$status, $output] = $this->child('128M', 'require $argv[1];
' . $open . '
$rows = [];
for ($i = 0; $i < 10000; $i++) {
    $rows[] = ["number" => $i, "tag" => "group" . ($i % 100), "payload" => str_repeat("t", 80)];
}
echo $db->insert("memory", $rows)["n"];', [self::artifact(), $dir]);
        $this->assertSame([0, '10000'], [$status, $output]);
        [$status, $output] = $this->child(self::MINIMUM_LIMIT, 'require $argv[1];
' . $open . '
$tags = array_unique(array_column($db->find("memory", ["tag" => "group5"]), "number"));
sort($tags);
echo json_encode([$tags, $db->sum("memory", "number", ["number" => ["\$gte" => 5000]]), count(glob($argv[2] . "*.ndb4/generations/*/segments/s*.jsonl"))]);', [self::artifact(), $dir]);
        $this->assertSame(0, $status, $output);
        $this->assertSame([range(5, 9995, 100), 37497500, 100], json_decode($output, true), $output);
    }
}
