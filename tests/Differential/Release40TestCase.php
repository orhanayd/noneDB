<?php

namespace noneDB\Tests\Differential;

use noneDB\Tests\RegressionTestCase;

/**
 * The released 4.0.0 and the current engine on one directory, each in processes of its own, and a model that says
 * what every view has to be (a database 4.0.0 wrote needs no migration: Release40CompatibilityTest and the classes
 * beside it).
 *
 * 4.0.0 is its noneDB.php from the git tag v4.0.0 (tests/Migration/fixtures/releases/noneDB-4.0.0.inc, written by
 * tools/make-migration-fixtures.php); the current engine is the test build (in a NONEDB_CACHE_CHECK run with the
 * cache check). Expected values come from the model in the test process, a PHP array the same operations are applied
 * to, never from either engine. A test class adds operations with moreOperations() (what a process does) and
 * applyOther() (what they do to the model), and says what to ask with probes().
 */
abstract class Release40TestCase extends RegressionTestCase
{
    /** What a process does with its engine: the operations of a job, then what it sees (one line of JSON) */
    protected const BODY = <<<'PHP'
$job = json_decode((string)file_get_contents($argv[1]), true);
$out = ['version' => noneDB::VERSION, 'n' => [], 'views' => []];
foreach ($job['dbs'] as $name => $spec) {
    $db = new noneDB($spec['config']);
    $out['n'][$name] = [];
    $run = function ($db, $name, $op) use (&$run, $more) {
        switch ($op[0]) {
            case 'insert':
                $r = $db->insert($name, $op[1]);
                break;
            case 'update':
                $r = $db->update($name, [$op[1], ['set' => $op[2]]]);
                break;
            case 'delete':
                $r = $db->delete($name, $op[1]);
                break;
            case 'fieldIndex':
                $r = ['n' => $db->createFieldIndex($name, $op[1])['success']];
                break;
            case 'spatialIndex':
                $r = ['n' => $db->createSpatialIndex($name, $op[1])['success']];
                break;
            case 'compact':
                $r = ['n' => $db->compact($name)['success']];
                break;
            case 'toShards':
                $r = ['n' => $db->convertToSharded($name)['success']];
                break;
            case 'fails':
                // ['fails', operation]: the operation has to throw; its answer is the code and the class
                try {
                    $run($db, $name, $op[1]);
                    $r = ['n' => 'no failure'];
                } catch (\Throwable $e) {
                    $r = ['n' => ['code' => $e->getCode(), 'class' => get_class($e)]];
                }
                break;
            default:
                $r = $more($db, $name, $op); // the operations a test class adds (moreOperations())
        }
        return $r['error'] ?? $r['n'];
    };
    foreach ($spec['ops'] as $op) {
        $out['n'][$name][] = $run($db, $name, $op);
    }
    if ($spec['probes'] !== null) {
        $keys = function (array $rows) {
            $keys = array_column($rows, 'key');
            sort($keys);
            return $keys;
        };
        $all = $db->find($name, 0);
        usort($all, function ($a, $b) {
            return $a['key'] <=> $b['key'];
        });
        $view = ['records' => $all, 'count' => $db->count($name), 'by' => [], 'box' => [], 'near' => []];
        foreach ($spec['probes']['by'] as [$field, $value]) {
            $view['by'][] = $keys($db->find($name, [$field => $value]));
        }
        foreach ($spec['probes']['box'] as $b) {
            $view['box'][] = $keys($db->withinBBox($name, 'loc', $b[0], $b[1], $b[2], $b[3]));
        }
        foreach ($spec['probes']['near'] as $c) {
            $view['near'][] = $keys($db->withinDistance($name, 'loc', $c[0], $c[1], $c[2]));
        }
        $info = $db->getShardInfo($name);
        $view['sharded'] = $info['sharded'];
        $view['nextKey'] = $info['nextKey'];
        $view['integrity'] = $db->checkIntegrity($name)['ok'];
        $out['views'][$name] = $view;
    }
}
echo json_encode($out, JSON_PRESERVE_ZERO_FRACTION), "\n";
if (!empty($job['hold'])) {
    fflush(STDOUT);
    sleep(300); // the test kills this process: nothing of it runs at its end (a write buffer stays as it is)
}
PHP;


    /** @var array<string, array<int, array>> the records each database holds, by key */
    protected $model = [];
    /** @var array<string, int> the key each database gives next */
    protected $next = [];
    /** @var string[] */
    protected $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }


    /**
     * PHP source of a closure ($db, $name, $op) for the operations a test class adds to the ones every process knows
     * (insert, update, delete, fieldIndex, spatialIndex, compact, toShards, fails): it returns ['n' => answer]
     */
    protected static function moreOperations(): string
    {
        return 'function ($db, $name, $op) { throw new \LogicException("no operation " . $op[0]); }';
    }

    /** What an operation of moreOperations() does to the model: its answer */
    protected function applyOther(string $name, array $op)
    {
        return true; // fieldIndex, spatialIndex, compact, toShards: the records stay as they are
    }

    /** What to ask about a database as the model holds it now: ['by' => [[field, value]], 'box' => [...], 'near' => [...]] */
    abstract protected function probes(string $name): array;

    /** The noneDB.php of the release 4.0.0: of the fixtures, else from the tag (a missing one is no reason to skip) */
    protected static function release(): string
    {
        $file = dirname(__DIR__) . '/Migration/fixtures/releases/noneDB-4.0.0.inc';
        if (!is_file($file)) {
            $root = dirname(__DIR__, 2);
            $code = (string)@shell_exec('git -C ' . escapeshellarg($root) . ' show v4.0.0:noneDB.php 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null'));
            if (strpos($code, "const VERSION = '4.0.0'") === false) {
                self::fail('no released 4.0.0 engine: run php tools/make-migration-fixtures.php (it takes it from the git tag v4.0.0)');
            }
            $file = dirname(__DIR__) . '/build/noneDB-4.0.0.inc';
            file_put_contents($file, $code);
        }
        return $file;
    }

    /**
     * Run a job with one engine in a process of its own (null: the current engine)
     * @param bool $kill kill the process once it has answered (it waits for that)
     */
    protected function engine(?string $release, array $dbs, bool $kill = false): array
    {
        $job = sys_get_temp_dir() . '/nonedb_release_job_' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($job, json_encode(['dbs' => $dbs, 'hold' => $kill], JSON_PRESERVE_ZERO_FRACTION));
        $this->files[] = $job;
        // $more($db, $name, $op): the operations of the test class, as ['n' => answer] or ['error' => message]
        $body = "ini_set('serialize_precision', '-1');\n\$more = " . static::moreOperations() . ";\n" . self::BODY;
        if ($release === null) {
            $script = $this->childScript($body);
        } else {
            $script = sys_get_temp_dir() . '/nonedb_release_' . bin2hex(random_bytes(6)) . '.php';
            file_put_contents($script, "<?php\nrequire " . var_export($release, true) . ";\n" . $body);
            $this->files[] = $script;
        }
        $who = $release === null ? 'the current engine' : '4.0.0';
        $proc = proc_open([PHP_BINARY, $script, $job], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $line = (string)fgets($pipes[1]);
        if ($kill) {
            proc_terminate($proc, 9);
        }
        $rest = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($proc);
        $out = json_decode($line, true);
        $this->assertIsArray($out, "$who gave no answer: $line$rest$errors");
        $this->assertSame('', trim($rest . $errors), "$who printed something else");
        $this->assertSame($release === null ? \noneDB::VERSION : '4.0.0', $out['version'], $who);
        return $out;
    }


    protected static function holds(int $key, array $record, array $filter): bool
    {
        foreach ($filter as $field => $value) {
            if ($field === 'key') {
                if (is_array($value) ? !in_array($key, $value, true) : $key !== $value) {
                    return false;
                }
            } elseif (!array_key_exists($field, $record) || $record[$field] !== $value) {
                return false;
            }
        }
        return true;
    }

    /** Apply operations to the model of a database: what each of them has to answer */
    protected function apply(string $name, array $ops): array
    {
        $this->model[$name] = $this->model[$name] ?? [];
        $this->next[$name] = $this->next[$name] ?? 0;
        $answers = [];
        foreach ($ops as $op) {
            if ($op[0] === 'insert') {
                $records = array_is_list($op[1]) ? $op[1] : [$op[1]];
                foreach ($records as $record) {
                    $this->model[$name][$this->next[$name]++] = $record;
                }
                $answers[] = count($records);
            } elseif ($op[0] === 'update' || $op[0] === 'delete') {
                $hits = 0;
                foreach ($this->model[$name] as $key => $record) {
                    if (!self::holds($key, $record, $op[1])) {
                        continue;
                    }
                    $hits++;
                    if ($op[0] === 'delete') {
                        unset($this->model[$name][$key]);
                        continue;
                    }
                    foreach ($op[2] as $field => $value) {
                        $this->assertNotSame($value, $record[$field] ?? null, 'an update of the scenario changes its record');
                        $this->model[$name][$key][$field] = $value;
                    }
                }
                $this->assertGreaterThan(0, $hits, 'an operation of the scenario matches something');
                $answers[] = $hits;
            } else {
                $answers[] = $this->applyOther($name, $op);
            }
        }
        return $answers;
    }

    /** Meters between two points on a sphere of 6371 km (docs/SPATIAL.md) */
    protected static function meters(float $lon1, float $lat1, float $lon2, float $lat2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;
        return 2 * 6371000 * asin(min(1.0, sqrt($a)));
    }


    /** What a database holds and answers by the model */
    protected function expected(string $name, array $probes, bool $sharded): array
    {
        $records = $this->model[$name];
        ksort($records);
        $keysOf = function (callable $holds) use ($records): array {
            return array_keys(array_filter($records, $holds));
        };
        $view = ['records' => [], 'count' => count($records), 'by' => [], 'box' => [], 'near' => []];
        foreach ($records as $key => $record) {
            $view['records'][] = $record + ['key' => $key];
        }
        foreach ($probes['by'] as [$field, $value]) {
            $view['by'][] = $keysOf(function ($record) use ($field, $value) {
                return array_key_exists($field, $record) && $record[$field] === $value;
            });
        }
        foreach ($probes['box'] as $b) {
            $view['box'][] = $keysOf(function ($record) use ($b) {
                [$lon, $lat] = $record['loc']['coordinates'];
                return $lon >= $b[0] && $lon <= $b[2] && $lat >= $b[1] && $lat <= $b[3];
            });
        }
        foreach ($probes['near'] as $c) {
            $view['near'][] = $keysOf(function ($record) use ($c) {
                return self::meters($c[0], $c[1], $record['loc']['coordinates'][0], $record['loc']['coordinates'][1]) <= $c[2];
            });
        }
        return $view + ['sharded' => $sharded, 'nextKey' => $this->next[$name], 'integrity' => true];
    }

    /** The files of a store by the kind of what they hold: [normative => [path => hash], derived => [path => hash]] */
    protected function filesOf(string $dir): array
    {
        $files = ['normative' => [], 'derived' => []];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($dir)));
            if (preg_match('#(?:\.jsonl|/FORMAT|/CURRENT|/metadata|/shards\.json|/indexes\.json|^STORE|^STORE\.2)$#', $path)) {
                $files['normative'][$path] = hash_file('sha256', $file->getPathname());
            } elseif (preg_match('#\.(?:kix|fx|gfx|rx|grx)$#', $path)) {
                $files['derived'][$path] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files['normative']);
        ksort($files['derived']);
        return $files;
    }

    protected function copyOf(string $dir): string
    {
        $copy = rtrim($dir, '/') . '-copy/';
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        mkdir($copy, 0777, true);
        foreach ($walk as $file) {
            $to = $copy . substr($file->getPathname(), strlen($dir));
            $file->isDir() ? mkdir($to, 0777, true) : copy($file->getPathname(), $to);
        }
        return $copy;
    }

    /** Ask an engine what it sees and compare it with the model, member by member */
    protected function assertSees(?string $release, array $specs, string $when, array $ops = [], ?array $ask = null): void
    {
        $dbs = [];
        $probes = [];
        $answers = [];
        foreach ($specs as $name => [$config]) {
            $answers[$name] = $this->apply($name, $ops[$name] ?? []);
            $probes[$name] = $ask ?? $this->probes($name);
            $dbs[$name] = ['config' => $config, 'ops' => $ops[$name] ?? [], 'probes' => $probes[$name]];
        }
        $out = $this->engine($release, $dbs);
        $who = ($release === null ? 'the current engine' : '4.0.0') . ", $when";
        foreach ($specs as $name => [$config, $sharded]) {
            $this->assertSame($answers[$name], $out['n'][$name], "$who: the answers of the operations on $name");
            foreach ($this->expected($name, $probes[$name], $sharded) as $member => $value) {
                $this->assertSame($value, $out['views'][$name][$member], "$who: $name, $member");
            }
        }
    }
}
