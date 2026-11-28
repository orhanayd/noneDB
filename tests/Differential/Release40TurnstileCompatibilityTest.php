<?php

namespace noneDB\Tests\Differential;

use noneDB\Tests\RegressionTestCase;

/**
 * The turnstile files of writerPriority (STORAGE_FORMAT.md §4.2.2, .nonedb-maintenance/turnstile/{locator}) are
 * harmless to the released 4.0.0: a store whose databases have them is read, written, compacted, dropped, made again
 * and key-rotated by 4.0.0, each engine in a process of its own, taking turns; after every turn both engines see what
 * the test's model holds. 4.0.0 never looks at the files, and the current engine with writerPriority goes on with
 * them (a rotated key: turnstiles of the new locators beside the old ones, which nothing reads).
 */
class Release40TurnstileCompatibilityTest extends RegressionTestCase
{
    /** @var string[] */
    private $scripts = [];

    protected function tearDown(): void
    {
        foreach ($this->scripts as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private static function release(): string
    {
        $file = dirname(__DIR__) . '/Migration/fixtures/releases/noneDB-4.0.0.inc';
        if (!is_file($file)) {
            $file = dirname(__DIR__) . '/build/noneDB-4.0.0.inc';
        }
        if (!is_file($file)) {
            self::fail('no released 4.0.0 engine: run php tools/make-migration-fixtures.php (it takes it from the git tag v4.0.0)');
        }
        return $file;
    }

    /** Run $body in a process of 4.0.0 ($release) or the current engine; it echoes JSON, returned decoded */
    private function run40(bool $release, string $body): array
    {
        if ($release) {
            $script = sys_get_temp_dir() . '/nonedb_release_turnstile_' . bin2hex(random_bytes(6)) . '.php';
            file_put_contents($script, "<?php\nerror_reporting(E_ALL);\nini_set('display_errors', 'stderr');\nrequire "
                . var_export(self::release(), true) . ";\n" . $body);
            $this->scripts[] = $script;
        } else {
            $script = $this->childScript($body);
        }
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($proc);
        $value = json_decode((string)$out, true);
        $this->assertIsArray($value, ($release ? '4.0.0' : 'the current engine') . " gave no answer: $out$err");
        $this->assertSame('', trim((string)$err), 'nothing else printed');
        return $value;
    }

    private function config(string $key, bool $priority): string
    {
        $config = ['secretKey' => $key, 'dbDir' => $this->testDbDir, 'shardSize' => 5, 'lockTimeout' => 5];
        if ($priority) {
            $config['writerPriority'] = true;
        }
        return var_export($config, true);
    }

    /** What an engine sees: database => [key => v] of every record, and the count; plus its version */
    private function view(bool $release, string $key, array $dbs): array
    {
        return $this->run40($release, '$db = new noneDB(' . $this->config($key, !$release) . ');
$view = ["version" => noneDB::VERSION];
foreach (' . var_export($dbs, true) . ' as $name) {
    $rows = [];
    foreach ($db->find($name, 0) as $r) { $rows[$r["key"]] = $r["v"]; }
    ksort($rows);
    $view[$name] = [$rows, $db->count($name)];
}
echo json_encode($view);');
    }

    private function assertBothSee(array $model, string $key, string $when): void
    {
        foreach ([true, false] as $release) {
            $view = $this->view($release, $key, array_keys($model));
            $this->assertSame($release ? '4.0.0' : \noneDB::VERSION, $view['version']);
            foreach ($model as $name => $rows) {
                $this->assertSame([$rows, count($rows)], [array_map('intval', $view[$name][0] ?? []), $view[$name][1]], "$when: " . ($release ? '4.0.0' : 'current') . " sees $name");
            }
        }
    }

    /**
     * @test 4.0.0 reads, writes, compacts, drops, makes again and rotates the key of a store with turnstile files;
     * the current engine with writerPriority takes turns with it on the same directory
     */
    public function release40ServesAStoreWithTurnstiles(): void
    {
        $key1 = 'turnstile-key-one';
        $key2 = 'turnstile-key-two';
        // The current engine with writerPriority: two databases (a sharded, b single), their turnstiles made
        $made = $this->run40(false, '$db = new noneDB(' . $this->config($key1, true) . ');
$a = []; $b = [];
for ($i = 0; $i < 12; $i++) { $a[] = ["v" => $i]; }
echo json_encode([$db->insert("a", $a)["n"], $db->insert("b", [["v" => 100], ["v" => 101]])["n"]]);');
        $this->assertSame([12, 2], $made);
        $turnstiles = $this->testDbDir . '.nonedb-maintenance/turnstile/';
        $this->assertFileExists($turnstiles . $this->locatorOf('a', $key1));
        $this->assertFileExists($turnstiles . $this->locatorOf('b', $key1));
        $model = ['a' => range(0, 11), 'b' => [100, 101]];
        $this->assertBothSee($model, $key1, 'made');

        // 4.0.0 writes and compacts a, drops b
        $this->assertSame([1, 1, 1, true, true], $this->run40(true, '$db = new noneDB(' . $this->config($key1, false) . ');
echo json_encode([$db->insert("a", ["v" => 12])["n"], $db->update("a", [["key" => 0], ["set" => ["v" => 50]]])["n"],
    $db->delete("a", ["key" => 1])["n"], $db->compact("a")["success"], $db->dropDB("b")["success"]]);'));
        $model['a'][0] = 50;
        unset($model['a'][1]);
        $model['a'][12] = 12;
        ksort($model['a']);
        unset($model['b']);
        $this->assertBothSee($model, $key1, '4.0.0 wrote, compacted, dropped');
        $this->assertFileExists($turnstiles . $this->locatorOf('b', $key1), 'left with the dropped database');

        // The current engine makes b again (its turnstile is the one left), 4.0.0 writes to it
        $this->assertSame([1], $this->run40(false, '$db = new noneDB(' . $this->config($key1, true) . ');
echo json_encode([$db->insert("b", ["v" => 200])["n"]]);'));
        $this->assertSame([1], $this->run40(true, '$db = new noneDB(' . $this->config($key1, false) . ');
echo json_encode([$db->insert("b", ["v" => 201])["n"]]);'));
        $model['b'] = [200, 201];
        $this->assertBothSee($model, $key1, 'b made again');

        // 4.0.0 rotates the key (maintenance of the whole store): the new locators' turnstiles come with their first use
        $this->assertSame([true], $this->run40(true, 'echo json_encode([noneDB::migrateKey(' . var_export($this->testDbDir, true) . ', '
            . var_export($key1, true) . ', ' . var_export($key2, true) . ')["success"]]);'));
        $this->assertBothSee($model, $key2, 'key rotated by 4.0.0');
        $this->assertFileExists($turnstiles . $this->locatorOf('a', $key2));
        $this->assertFileExists($turnstiles . $this->locatorOf('a', $key1), 'the old one stays, read by nothing');
        $this->assertSame(['ok' => true], $this->run40(false, '$db = new noneDB(' . $this->config($key2, true) . ');
$a = $db->checkIntegrity("a"); $b = $db->checkIntegrity("b");
echo json_encode(["ok" => $a["ok"] && $b["ok"]]);'));
    }
}
