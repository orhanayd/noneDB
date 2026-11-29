<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\CacheCoherence;
use noneDB\Tests\Support\CacheRegistry;
use noneDB\Tests\Support\Testing;

/**
 * The registry of the caches (tests/Support/CacheRegistry.php, docs/ARCHITECTURE.md "Caches"): it names every cache
 * of the Runtime and the Kernel and nothing else, every cache has a rule of the cache coherence check or the reason it
 * has none, and every function that drops caches does with each cache what the registry says.
 *
 * The functions are characterized with entries put in place by hand: an entry of every cache for two databases (A,
 * the one the function is called for, and B beside it), for four segments (main, s1, s2, s11: s11 begins with the
 * digit of s1) of the active generation and some of another generation. Values the functions read themselves (the
 * paths of a name, the active generation, the FORMAT record, the open LOCK files) are the engine's. The function runs
 * once; then every entry is looked for. What it has to leave is the registry's word for the function, worked out per
 * entry by this class (expected()), never read from the engine.
 */
class CacheRegistryTest extends RegressionTestCase
{
    private const A = 'rga';
    private const B = 'rgb';
    private const SEGMENTS = ['main', 's1', 's2', 's11'];
    /** The caches whose entries keep a database the process forgets the idle ones of (with an open LOCK file) */
    private const INDEXES = ['staticIndexCache', 'staticFieldIndexCache', 'staticSpatialIndexCache', 'staticGlobalSpatialIndexCache'];

    /** @var \noneDB|null an instance with caches of its own */
    private $own = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutCacheCheck('puts entries of files that are not there into the caches of the process');
    }

    protected function tearDown(): void
    {
        $this->own = null;
        parent::tearDown();
    }

    /** @test The registry names every cache of the Runtime and the Kernel, and everything else they hold is no cache */
    public function theRegistryNamesEveryCacheOfTheRuntimeAndTheKernel(): void
    {
        $db = $this->db();
        $kernel = Testing::kernel($db);
        $runtime = array_values(array_filter(array_keys(Testing::state()), function ($name) {
            return strncmp($name, 'instance ', 9) !== 0;
        }));
        $kernelNames = Testing::values($db);

        $registeredRuntime = [];
        $registeredKernel = [];
        $views = [];
        foreach (CacheRegistry::CACHES as $name => $cache) {
            $this->assertContains($cache['owner'], ['runtime', 'linked', 'kernel'], $name);
            $this->assertSame(CacheRegistry::FUNCTIONS, array_keys($cache['drops']), "$name: what every function does with it, in the order of FUNCTIONS");
            foreach ($cache['drops'] as $function => $action) {
                $this->assertContains($action, ['keep', 'all', 'database', 'written', 'shard', 'unkinded', 'idle', 'inner-written', 'inner-shard', 'renewed'], "$name, $function");
            }
            foreach ($cache['by'] as $by) {
                $this->assertContains($by, ['segment', 'generation', 'lock', 'name', 'process', 'handles'], $name);
            }
            if ($cache['owner'] === 'kernel') {
                $registeredKernel[] = $name;
            } else {
                $registeredRuntime[] = $name;
            }
            if ($cache['owner'] === 'linked') {
                $registeredKernel[] = $cache['view'];
                $views[] = $cache['view'];
            }
        }
        $notRuntime = $notKernel = [];
        foreach (CacheRegistry::NOT_CACHES as $name => [$owner, $what]) {
            $this->assertNotSame('', $what, $name);
            if ($owner === 'runtime') {
                $notRuntime[] = $name;
            } else {
                $notKernel[] = $name;
            }
        }
        $this->assertSame([], array_intersect($registeredRuntime, $notRuntime), 'a value of the Runtime is a cache or none');
        $this->assertSame([], array_intersect($registeredKernel, $notKernel), 'a value of the Kernel is a cache or none');
        $this->assertSame(self::sorted($runtime), self::sorted(array_merge($registeredRuntime, $notRuntime)), 'the values of the Runtime');
        $this->assertSame(self::sorted($kernelNames), self::sorted(array_merge($registeredKernel, $notKernel)), 'the values of the Kernel');
        // The views linked to the process-wide caches are the registry's linked caches (Kernel::linkCaches())
        $this->assertSame(self::sorted($views), self::sorted(array_keys($kernel->linked)), 'the linked views');
    }

    /** @test Every cache has a rule of the cache coherence check, which names it, or the reason it has none */
    public function everyCacheHasACoherenceRuleOrTheReasonItHasNone(): void
    {
        $this->assertSame([], array_intersect_key(CacheCoherence::RULES, CacheCoherence::NO_RULE), 'a rule or a reason, not both');
        $this->assertSame(self::sorted(array_keys(CacheRegistry::CACHES)), self::sorted(array_keys(CacheCoherence::RULES + CacheCoherence::NO_RULE)));
        $source = (string)file_get_contents(dirname(__DIR__) . '/Support/CacheCoherence.php');
        $code = substr($source, 0, (int)strpos($source, 'public const RULES'));
        foreach (CacheCoherence::RULES as $name => $rule) {
            $cache = CacheRegistry::CACHES[$name];
            $names = $cache['owner'] === 'kernel' ? ['->' . $name] : ["'$name'"];
            if ($cache['owner'] === 'linked') {
                $names[] = '->' . $cache['view'];
            }
            $found = false;
            foreach ($names as $needle) {
                $found = $found || preg_match('/' . preg_quote($needle, '/') . '(?!\w)/', $code) === 1;
            }
            $this->assertTrue($found, "the rule for $name ($rule) names it");
        }
        foreach (CacheCoherence::NO_RULE as $name => $reason) {
            $this->assertNotSame('', $reason, $name);
        }
    }

    public static function functions(): array
    {
        $cases = [];
        foreach (CacheRegistry::FUNCTIONS as $function) {
            if ($function === 'forgetIdleDatabases') {
                // A is kept by what the process holds of it, one thing at a time; B is idle
                $cases["$function, A kept by its indexes"] = [$function, false, 'index'];
                $cases["$function, A kept by its open LOCK file"] = [$function, false, 'handle'];
                continue;
            }
            $cases["$function, the process-wide caches"] = [$function, false];
            if (in_array($function, CacheRegistry::PER_INSTANCE, true)) {
                $cases["$function, an instance with caches of its own"] = [$function, true];
            }
        }
        return $cases;
    }

    /**
     * @test
     * @dataProvider functions
     */
    public function eachFunctionDoesWithEveryCacheWhatTheRegistrySays(string $function, bool $own, string $keptBy = ''): void
    {
        $maker = $this->db(['cacheMemoryLimit' => 0, 'writerPriority' => true]);
        foreach ([self::A, self::B] as $name) {
            $this->assertSame(1, $maker->insert($name, [['n' => 1]])['n']);
        }
        $db = $maker;
        if ($own) {
            \noneDB::disableStaticCache();
            try {
                $this->own = $db = $this->db(['cacheMemoryLimit' => 0, 'writerPriority' => true]);
            } finally {
                \noneDB::enableStaticCache();
            }
            $this->assertSame([], Testing::kernel($db)->linked);
            foreach ([self::A, self::B] as $name) {
                $this->assertSame(1, $db->count($name));
            }
        }
        $homes = [];
        foreach ([self::A, self::B] as $name) {
            $homes[$name] = Testing::call($db, 'dbHome', $name);
            $this->assertSame($homes[$name] . 'generations/1/', Testing::call($db, 'genDir', $name));
        }

        if ($function === 'bumpEpoch') {
            // Under the database's exclusive lock: the entries are put in place inside the session, looked for after
            // the function, and the session goes on with empty caches
            $result = null;
            Testing::call($db, 'withLock', self::A, true, function () use ($db, $homes, &$result) {
                $planted = $this->plant($db, $homes, true);
                Testing::call($db, 'bumpEpoch', self::A);
                $result = [$planted, $this->left($db, $planted)];
                $this->emptyPlanted($db);
            });
            [$planted, $left] = $result;
        } else {
            $planted = $this->plant($db, $homes);
            if ($function === 'forgetIdleDatabases') {
                // B is idle: the process holds no index of it and no LOCK handle. A keeps one of the two
                $this->idle($db, $homes, $planted, self::B, true, true);
                $this->idle($db, $homes, $planted, self::A, $keptBy === 'handle', $keptBy === 'index');
            }
            $this->runFunction($db, $function);
            $left = $this->left($db, $planted);
        }

        $wrong = [];
        $checked = [];
        foreach ($planted as $i => $entry) {
            $action = CacheRegistry::CACHES[$entry['cache']]['drops'][$function];
            $expected = self::expected($action, $entry);
            $checked[$entry['cache']] = true;
            $what = $entry['cache'] . ' ' . str_replace($this->testDbDir, '', (string)$entry['key']);
            if (!empty($entry['whole'])) {
                if ($expected === true ? !$left[$i]['there'] : !$left[$i]['emptied']) {
                    $wrong[] = "$what is " . ($expected === true ? 'changed' : 'not emptied') . " ($action)";
                }
            } elseif ($expected === 'renewed') {
                if (!$left[$i]['there'] || $left[$i]['value'] === $entry['value']) {
                    $wrong[] = "$what is " . ($left[$i]['there'] ? 'as it was' : 'gone') . " ($action)";
                }
            } elseif ($expected === true && !$left[$i]['there']) {
                $wrong[] = "$what is gone ($action)";
            } elseif ($expected === false && $left[$i]['there']) {
                $wrong[] = "$what is still there ($action)";
            } elseif (is_array($expected) && $left[$i]['value'] !== $expected) {
                $wrong[] = "$what holds " . json_encode($left[$i]['value']) . ', expected ' . json_encode($expected) . " ($action)";
            } elseif ($expected === true && $left[$i]['value'] !== $entry['value']) {
                $wrong[] = "$what was changed ($action)";
            }
        }
        // Every cache was looked at (turnstiles: of both databases, the instance takes them with writerPriority), but
        // those that hold nothing in the case (what keeps a database is taken from both databases but one thing)
        $none = $keptBy === 'index' ? ['lockHandles'] : ($keptBy === 'handle' ? self::INDEXES : []);
        $this->assertSame(self::sorted(array_diff(array_keys(CacheRegistry::CACHES), $none)), self::sorted(array_keys($checked)));
        $this->assertSame([], $wrong, "$function does with the caches what the registry says");
    }

    /**
     * What an entry has to be after a function: true (there, as it was), false (gone), 'renewed' (there, with another
     * value), or the value it has to hold
     */
    private static function expected(string $action, array $entry)
    {
        $ofA = $entry['db'] === self::A;
        switch ($action) {
            case 'keep':
                return true;
            case 'all':
                return false;
            case 'database':
                return !$ofA;
            case 'written':
                // of A, a file of one segment of the active generation other than s1 stays
                return !$ofA || ($entry['active'] === true && $entry['seg'] !== null && $entry['seg'] !== 's1');
            case 'shard':
                return !$ofA || $entry['active'] !== true || $entry['seg'] !== 's1';
            case 'unkinded':
                return !$ofA || (is_array($entry['value']) && isset($entry['value']['kind']));
            case 'idle':
                return $ofA || $entry['db'] === null;
            case 'renewed':
                return $ofA ? 'renewed' : true;
            case 'inner-written':
                // uncheckpointed: lock path => [segment name or shard id => shard id]
                if (!$ofA) {
                    return true;
                }
                $value = $entry['value'];
                unset($value[1]);
                return $value;
            case 'inner-shard':
                // segWrites: lock path => ['seq', 'paths' => [data path => seq]]
                if (!$ofA) {
                    return true;
                }
                $value = $entry['value'];
                foreach ($value['paths'] as $path => $unused) {
                    if (substr($path, -strlen('/generations/1/segments/s1.jsonl')) === '/generations/1/segments/s1.jsonl') {
                        unset($value['paths'][$path]);
                    }
                }
                return $value;
        }
        throw new \LogicException("no action $action");
    }

    private function runFunction(\noneDB $db, string $function): void
    {
        switch ($function) {
            case 'invalidateDbCaches':
            case 'refreshDbCaches':
            case 'forgetDatabaseLayout':
                Testing::call($db, $function, self::A);
                return;
            case 'invalidateWrittenSegments':
                Testing::call($db, $function, self::A, ['s1' => true]);
                return;
            case 'forgetShards':
                Testing::call($db, $function, self::A, [1]);
                return;
            case 'evictCaches':
                // A limit no process is under: everything the limit may drop goes (two databases: none is forgotten)
                Testing::set('cacheMemoryLimit', 1);
                try {
                    Testing::call($db, 'evictCaches');
                } finally {
                    Testing::set('cacheMemoryLimit', 0);
                }
                return;
            case 'forgetIdleDatabases':
                Testing::call($db, $function);
                return;
            case 'clearStaticCache':
                \noneDB::clearStaticCache();
                return;
        }
        throw new \LogicException("no function $function");
    }

    /** Take away what the process holds of a database: its index entries, its open LOCK file */
    private function idle(\noneDB $db, array $homes, array &$planted, string $dbname, bool $indexes, bool $handle): void
    {
        $maps = ($indexes ? self::INDEXES : []) + ($handle ? [4 => 'lockHandles'] : []);
        foreach ($maps as $name) {
            $map = $this->map($db, $name);
            foreach ($planted as $i => $entry) {
                if ($entry['cache'] === $name && $entry['db'] === $dbname) {
                    if ($name === 'lockHandles') {
                        fclose($map[$entry['key']]['fp']);
                    }
                    unset($map[$entry['key']], $planted[$i]);
                }
            }
            $this->setMap($db, $name, $map);
        }
    }

    /** The map of a cache the instance works on: its own view of a linked cache, else the process-wide map */
    private function map(\noneDB $db, string $name)
    {
        $cache = CacheRegistry::CACHES[$name];
        if ($cache['owner'] === 'kernel') {
            return Testing::getOf($db, $name);
        }
        return $cache['owner'] === 'linked' ? Testing::getOf($db, $cache['view']) : Testing::get($name);
    }

    private function setMap(\noneDB $db, string $name, $map): void
    {
        $cache = CacheRegistry::CACHES[$name];
        if ($cache['owner'] === 'kernel') {
            Testing::setOf($db, $name, $map);
        } elseif ($cache['owner'] === 'linked') {
            Testing::setOf($db, $cache['view'], $map);
        } else {
            Testing::set($name, $map);
        }
    }

    /**
     * Put an entry of every cache in place for both databases (a cache without keys keeps the engine's entries, which
     * the test checks are there); returns every entry: cache, key, its database (null: of none), whether it is of
     * the active generation (null: of no generation), its segment, its value
     */
    private function plant(\noneDB $db, array $homes, bool $inSession = false): array
    {
        $fingerprint = Testing::getOf($db, 'keyFingerprint');
        $tick = 1000;
        $entries = [];
        foreach (CacheRegistry::CACHES as $name => $cache) {
            $map = $this->map($db, $name);
            if ($cache['keys'] === []) {
                if (in_array('process', $cache['by'], true)) {
                    if ($map === [] && in_array('all', $cache['drops'], true)) {
                        $map = ['planted' => true]; // (something to drop)
                        $this->setMap($db, $name, $map);
                    }
                    $entries[] = ['cache' => $name, 'key' => null, 'db' => null, 'active' => null, 'seg' => null, 'value' => $map, 'whole' => true];
                    continue;
                }
                $found = [];
                foreach ($map as $key => $value) {
                    $of = $this->databaseOf((string)$key, $homes);
                    $entries[] = ['cache' => $name, 'key' => $key, 'db' => $of, 'active' => null, 'seg' => null, 'value' => $value];
                    $found[$of] = true;
                }
                // (inside a session of A the open file of its LOCK is the session's, not a kept handle)
                $this->assertTrue(isset($found[self::B]) && (isset($found[self::A]) || ($inSession && $name === 'lockHandles')), "the engine keeps $name of both databases");
                continue;
            }
            $map = [];
            foreach ([self::A, self::B] as $dbname) {
                $home = $homes[$dbname];
                foreach ($cache['keys'] as $template) {
                    foreach (strpos($template, '{seg}') !== false ? self::SEGMENTS : [null] as $seg) {
                        $key = strtr($template, ['{gen}' => $home . 'generations/1/', '{old}' => $home . 'generations/2/', '{lock}' => $home . 'LOCK',
                            '{seg}' => (string)$seg, '{name}' => $dbname, '{fp}' => $fingerprint]);
                        $value = $this->value($name, $key, $home, ++$tick);
                        $map[$key] = $value;
                        $active = strpos($template, '{gen}') !== false ? true : (strpos($template, '{old}') !== false ? false : null);
                        $entries[] = ['cache' => $name, 'key' => $key, 'db' => $dbname, 'active' => $active, 'seg' => $seg, 'value' => $value];
                    }
                }
            }
            $this->setMap($db, $name, $map);
        }
        Testing::set('cacheTick', $tick);
        return $entries;
    }

    /** Which of the two databases a key is of, null for none */
    private function databaseOf(string $key, array $homes): ?string
    {
        foreach ($homes as $name => $home) {
            if (strncmp($key, $home, strlen($home)) === 0 || $key === $name || substr($key, -strlen($name) - 1) === '|' . $name) {
                return $name;
            }
        }
        return null;
    }

    /** A value of the kind the cache holds (the functions read no more of it than that) */
    private function value(string $name, string $key, string $home, int $tick)
    {
        switch ($name) {
            case 'staticFieldIndexCache':
                if (substr($key, -3) === '.fx') {
                    return ['kind' => 'fx', 'planted' => $key];
                }
                return substr($key, -6) === '.jsonl' ? ['kind' => 'data', 'planted' => $key] : ['planted' => $key];
            case 'staticSpatialIndexCache':
                return ['kind' => 'rx', 'planted' => $key];
            case 'tailCache':
                return [0, 0, [], [], [], PHP_INT_MAX, 0, $tick];
            case 'cacheTouch':
                return $tick;
            case 'staticGlobalSkip':
                return [$home . 'generations/1/indexes/tok.gfx' => [1 => true]];
            case 'staticSegWrites':
                $paths = [];
                foreach (self::SEGMENTS as $i => $seg) {
                    $paths[$home . "generations/1/segments/$seg.jsonl"] = $i + 1;
                }
                return ['seq' => 4, 'paths' => $paths];
            case 'decodeDue':
                $due = [];
                foreach (self::SEGMENTS as $seg) {
                    $due[$home . "generations/1/segments/$seg.kix"] = true;
                }
                return $due;
            case 'uncheckpointed':
                return ['main' => null, 1 => 1, 2 => 2, 11 => 11];
            case 'staticGenerations':
                return '1:0badcafe';
            case 'staticGenerationFiles':
            case 'staticShardFilesUpTo':
                return 5;
            case 'staticDataSizes':
            case 'bufferEnds':
                return 100;
            case 'bufferCounts':
                return [100, 2];
            case 'staticDataEpochs':
                return '0badcafe';
            case 'secondaryChecked':
                return '0badcafe:100:12345';
            case 'staticVerifiedIndexes':
            case 'staticWritableIndexes':
            case 'unlockedLooks':
                return true;
            case 'parsedLockStates':
                return ['1:0badcafe', '1:0badcafe', [], false];
            default:
                return ['planted' => $key];
        }
    }

    /** What is left of every entry: whether it is there, and its value */
    private function left(\noneDB $db, array $entries): array
    {
        $maps = [];
        $left = [];
        foreach ($entries as $i => $entry) {
            $map = $maps[$entry['cache']] ?? ($maps[$entry['cache']] = $this->map($db, $entry['cache']));
            if (!empty($entry['whole'])) {
                // A value of the process as a whole: there = as it was, gone = emptied (it held something)
                $left[$i] = ['there' => $map === $entry['value'], 'value' => $map, 'emptied' => $map === [] && $entry['value'] !== []];
                continue;
            }
            $there = is_array($map) && array_key_exists($entry['key'], $map);
            $left[$i] = ['there' => $there, 'value' => $there ? $map[$entry['key']] : null];
        }
        return $left;
    }

    /** Empty every cache that was planted (inside a session: what the session goes on with) */
    private function emptyPlanted(\noneDB $db): void
    {
        foreach (CacheRegistry::CACHES as $name => $cache) {
            if ($cache['keys'] !== []) {
                $this->setMap($db, $name, []);
            }
        }
    }

    private static function sorted(array $names): array
    {
        $names = array_values(array_unique($names));
        sort($names);
        return $names;
    }
}
