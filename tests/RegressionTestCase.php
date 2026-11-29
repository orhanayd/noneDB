<?php

namespace noneDB\Tests;

/**
 * Base class for the CODE_REVIEW.md regression tests.
 *
 * Every test names the finding it covers (K-xx, Y-xx, O-xx, S-xx, ...). Scenarios that depend on
 * separate processes (locking, cross-process caches) run real child PHP processes.
 */
abstract class RegressionTestCase extends noneDBTestCase
{
    protected const SECRET = 'test_secret_key_for_unit_tests';

    /** @var string[] */
    private $tempFiles = [];

    protected function tearDown(): void
    {
        $this->setFaultHook(null);
        // Process-wide setting a test may have changed (the last instance's value counts)
        \noneDB\Tests\Support\Testing::set('cacheMemoryLimit', null); // automatic
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];
        \noneDB::enableStaticCache();
        parent::tearDown();
    }

    /**
     * Install (or remove) noneDB's test hook: callable($point, array $context), called at named points
     * of the write path ("append:after", "index:written", "rollback:truncate", "job:deferred", ...)
     */
    protected function setFaultHook(?callable $hook): void
    {
        \noneDB\Tests\Support\Testing::setFaultHook($hook);
    }

    /**
     * Set a private property of a given noneDB instance
     */
    protected function setInstanceProperty(\noneDB $db, string $name, $value): void
    {
        \noneDB\Tests\Support\Testing::setOf($db, $name, $value);
    }

    /**
     * Lines of a data file (complete lines only)
     */
    protected function dataLines(string $file): array
    {
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return [];
        }
        return array_values(array_filter(explode("\n", (string)file_get_contents($file)), 'strlen'));
    }

    /**
     * New instance on the test directory with extra config
     */
    protected function db(array $config = []): \noneDB
    {
        return new \noneDB(array_merge([
            'secretKey' => self::SECRET,
            'dbDir' => $this->testDbDir,
            'autoCreateDB' => true,
        ], $config));
    }

    /**
     * PHP expression creating a noneDB instance in a child process
     */
    protected function childDb(array $config = []): string
    {
        $config = array_merge(['secretKey' => self::SECRET, 'dbDir' => $this->testDbDir], $config);
        if (getenv('NONEDB_CACHE_CHECK_SINK') && !isset($config['lockTimeout'])) {
            // A NONEDB_CACHE_CHECK run: every session of every process holds its lock while it is checked, and locks
            // are not fair (a process that takes turns with others can wait for all of them): a test that sets no
            // timeout of its own is not about waiting, so its processes wait as long as the check needs
            $config['lockTimeout'] = 120;
        }
        return 'new \noneDB(' . var_export($config, true) . ')';
    }

    /**
     * Write a child script (body runs after the test build of noneDB.php and the test interface are loaded) and
     * return its path
     */
    protected function childScript(string $body): string
    {
        $path = sys_get_temp_dir() . '/nonedb_regression_' . bin2hex(random_bytes(6)) . '.php';
        // The test build (test seams included) and the test interface, as in this process
        // In a NONEDB_CACHE_CHECK run (noneDBTestCase::setUp) the process checks its lock sessions as this one does
        $check = "if (getenv('NONEDB_CACHE_CHECK_SINK')) {\n    require " . var_export(realpath(__DIR__ . '/Support/Formats.php'), true)
            . ";\n    require " . var_export(realpath(__DIR__ . '/Support/CacheCoherence.php'), true)
            . ";\n    \\noneDB\\Tests\\Support\\CacheCoherence::enable(" . self::CACHE_CHECK_LIMIT . ", getenv('NONEDB_CACHE_CHECK_SINK'));\n}\n";
        file_put_contents($path, "<?php\nerror_reporting(E_ALL);\nini_set('display_errors', 'stderr');\nrequire " . var_export(NONEDB_TEST_LIBRARY, true)
            . ";\nrequire " . var_export(realpath(__DIR__ . '/Support/Testing.php'), true) . ";\n" . $check . $body);
        $this->tempFiles[] = $path;
        return $path;
    }

    /**
     * Run PHP code in a separate process and return its stdout (stderr into it). No shell: the arguments arrive as
     * they are given (on Windows escapeshellarg() turns every double quote into a space, so JSON would not)
     */
    protected function runChild(string $body, array $args = [], array $flags = []): string
    {
        $script = $this->childScript($body);
        $command = array_merge([PHP_BINARY], $flags, [$script], array_map('strval', $args));
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);
        return trim((string)$output);
    }

    /** @return string[] The flags that turn opcache on for a command-line process, or [] where there is none */
    protected function opcacheFlags(): array
    {
        $flags = ['-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0'];
        foreach ([[], ['-d', 'zend_extension=opcache']] as $load) {
            $probe = array_merge([PHP_BINARY], $load, $flags, ['-r', 'echo (int)(function_exists("opcache_get_status") && (opcache_get_status(false)["opcache_enabled"] ?? false));']);
            $process = proc_open($probe, [1 => ['pipe', 'w'], 2 => ['file', self::NULL_DEVICE, 'w']], $pipes);
            $answer = stream_get_contents($pipes[1]);
            proc_close($process);
            if (trim((string)$answer) === '1') {
                return array_merge($load, $flags);
            }
        }
        return [];
    }

    /**
     * Run the same script in $count processes at once (argv[1] = process number) and wait for all
     * @return string[] outputs
     */
    protected function runParallel(string $body, int $count): array
    {
        $script = $this->childScript($body);
        $procs = [];
        $pipesList = [];
        for ($i = 1; $i <= $count; $i++) {
            $cmd = [PHP_BINARY, $script, (string)$i];
            $pipes = [];
            $proc = proc_open(
                implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1',
                [1 => ['pipe', 'w']],
                $pipes
            );
            $procs[$i] = $proc;
            $pipesList[$i] = $pipes;
        }
        $outputs = [];
        foreach ($procs as $i => $proc) {
            $outputs[$i] = trim((string)stream_get_contents($pipesList[$i][1]));
            fclose($pipesList[$i][1]);
            proc_close($proc);
        }
        return $outputs;
    }

    /**
     * State record of a database's lock file: ['gen' => int, 'epoch' => ?string, 'flags' => string[]]
     */
    protected function lockState(string $dbName): array
    {
        $tokens = explode(' ', trim(\noneDB\Tests\Support\Formats::lockFileBytes($this->dbPath($dbName, 'lock'), 0, 128), " \0")); // the record: what follows is the transaction area
        $state = (string)array_shift($tokens);
        $epoch = strpos($state, ':') !== false ? substr($state, strpos($state, ':') + 1) : null;
        return ['gen' => (int)$state, 'epoch' => $epoch, 'flags' => array_values(array_filter($tokens, 'strlen'))];
    }

    /**
     * Write a database's state record as it is (space padded to 128 bytes)
     */
    protected function writeLockState(string $dbName, string $record): void
    {
        \noneDB::clearStaticCache(); // closes the kept lock handles
        file_put_contents($this->dbPath($dbName, 'lock'), str_pad($record, 128));
    }

    /**
     * Delete a database's lock file (a new, empty lock record is created on the next access)
     */
    protected function removeLockFile(string $dbName): void
    {
        \noneDB::clearStaticCache(); // closes the kept lock handles
        $this->assertTrue(unlink($this->dbPath($dbName, 'lock')));
    }

    /**
     * Records sorted by key, without "key"
     */
    protected function plain(array $records): array
    {
        usort($records, function ($a, $b) {
            return $a['key'] <=> $b['key'];
        });
        return array_map(function ($r) {
            unset($r['key']);
            return $r;
        }, $records);
    }
}
