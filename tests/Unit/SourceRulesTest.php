<?php

namespace noneDB\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * What a scan of the sources finds without running them, kept as rules: no method without a caller, no parameter
 * that is never read, imports that are exactly what a file calls, service handles that are exactly the services a
 * class uses, error suppression only where a failure is a value the caller reads.
 *
 * Each rule is a function of the sources as text (relative path => content). Its first test hands it the sources
 * as they are and expects no finding; its second test hands it a copy with a violation planted in it and expects
 * exactly that finding: a rule that finds nothing in a broken copy checks nothing.
 *
 * A source is read in the two forms the build makes of it (tools/build.php): the artifact's (lines marked
 * "// @test" and "// @test-begin" … "// @test-end" blocks left out) and the test build's ("// @prod" lines left
 * out). The lines keep their numbers.
 */
class SourceRulesTest extends TestCase
{
    /**
     * Parameters a signature must have although the function reads none of them: PHP calls the function with
     * them. "Class::method" => the parameters
     */
    private const SIGNATURE_PARAMETERS = [
        'noneDB::__unserialize' => ['$data'], // PHP's signature of the method (it throws: an instance is not serialized)
    ];

    /**
     * Parameters only the test build reads: the context of a fault point, the argument of a hook. The artifact's
     * callers pass a value they have at hand; a signature of its own for the artifact would put two forms of
     * every call into the sources.
     */
    private const TEST_BUILD_PARAMETERS = [
        'noneDB\Internal\Durability\FileIO::writeAll' => ['$path'],      // the writeFn hook is called with the file's path
        'noneDB\Internal\Recovery\TxnJournal::extend' => ['$dbname'],    // fault points txn:line, txn:lined
        'noneDB\Internal\Recovery\TxnJournal::commit' => ['$dbname'],    // fault points txn:commit, txn:committed
        'noneDB\Internal\Recovery\TxnJournal::finish' => ['$dbname'],    // fault points txn:end, txn:ended
        'noneDB\Internal\Recovery\TxnJournal::close' => ['$dbname'],     // fault point txn:close
    ];

    /**
     * Constants a source may name without importing them
     */
    private const UNIMPORTED_CONSTANTS = [
        'NONEDB_DEV_MODE', // the application's own constant: read only when it is defined (Configuration::isDevModeEnabled())
    ];

    /**
     * Functions a call of which may stand behind "@": file-system and stream calls (and preg_match on a pattern
     * the caller gave) whose failure is their return value, which the code reads; PHP adds a warning to it that
     * says the same and would go to the application's output or its error handler.
     */
    private const SUPPRESSED = ['fopen', 'file_get_contents', 'scandir', 'unlink', 'filesize', 'chmod', 'rename', 'fsync',
        'fclose', 'mkdir', 'stat', 'file_put_contents', 'rmdir', 'preg_match', 'flock', 'disk_free_space', 'touch',
        'stream_get_meta_data', 'copy', 'hash_file', 'fread'];

    /**
     * Of those, the ones whose result may be dropped (a statement of its own): giving back a lock or a handle,
     * removing a temporary file after a failure that is reported already, setting the permissions of a file
     * that was just made (a file system without them is no error), removing a directory when it is empty.
     */
    private const SUPPRESSED_UNREAD = ['fclose', 'flock', 'unlink', 'chmod', 'rmdir'];

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array<string, string> relative path => content of every PHP file under the directories */
    private static function sources(string ...$dirs): array
    {
        $sources = [];
        foreach ($dirs as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (substr((string)$file, -4) === '.php') {
                    $sources[str_replace('\\', '/', substr((string)$file, strlen(self::root()) + 1))] = (string)file_get_contents((string)$file);
                }
            }
        }
        ksort($sources);
        return $sources;
    }

    /** A source as one build has it: the lines of the other build empty */
    private static function form(string $code, bool $testBuild): string
    {
        $out = [];
        $inBlock = false;
        foreach (explode("\n", $code) as $line) {
            $marker = preg_match('#//\s*@(test-begin|test-end|test|prod)\s*$#', $line, $m) ? $m[1] : null;
            if ($marker === 'test-begin') {
                $inBlock = true;
            }
            $keep = $testBuild ? $marker !== 'prod' : !$inBlock && $marker !== 'test';
            if ($marker === 'test-end') {
                $inBlock = false;
            }
            $out[] = $keep ? $line : '';
        }
        return implode("\n", $out);
    }

    /** @return array<int, array{0: int|null, 1: string, 2: int}> the tokens of a source without whitespace and comments */
    private static function tokens(string $code): array
    {
        $out = [];
        $line = 1;
        foreach (token_get_all($code) as $token) {
            if (is_array($token)) {
                $line = $token[2] + substr_count($token[1], "\n");
                if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $out[] = [$token[0], $token[1], $token[2]];
                }
            } else {
                $out[] = [null, $token, $line];
            }
        }
        return $out;
    }

    /** The class a source declares: its full name ("noneDB" and "noneDBQuery" for their module traits), or null */
    private static function classOf(array $tokens): ?string
    {
        $namespace = '';
        foreach ($tokens as $i => [$id, $text]) {
            if ($id === T_NAMESPACE && in_array($tokens[$i + 1][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                $namespace = $tokens[$i + 1][1] . '\\';
            } elseif (($id === T_CLASS || $id === T_TRAIT) && $tokens[$i + 1][0] === T_STRING && ($tokens[$i - 1][0] ?? null) !== T_DOUBLE_COLON) {
                $name = $tokens[$i + 1][1];
                return $id === T_TRAIT ? substr($name, 0, (int)strpos($name, '_')) : $namespace . $name;
            }
        }
        return null;
    }

    /**
     * The imports of a source: [functions, constants, classes (alias => full name), token positions they take].
     * A closure's "use (...)" follows ")" and is none.
     */
    private static function imports(array $tokens): array
    {
        $functions = [];
        $constants = [];
        $classes = [];
        $taken = [];
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            if ($tokens[$i][0] !== T_USE || ($tokens[$i - 1][1] ?? '') === ')') {
                continue;
            }
            $kind = $tokens[$i + 1][0] === T_FUNCTION ? 'function' : ($tokens[$i + 1][0] === T_CONST ? 'const' : 'class');
            for ($j = $i + 1; $tokens[$j][1] !== ';'; $j++) {
                if (!in_array($tokens[$j][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }
                $name = ltrim($tokens[$j][1], '\\');
                if ($kind === 'function') {
                    $functions[$name] = $tokens[$j][2];
                } elseif ($kind === 'const') {
                    $constants[$name] = $tokens[$j][2];
                } else {
                    $alias = $tokens[$j + 1][0] === T_AS ? $tokens[$j + 2][1] : substr($name, (int)strrpos('\\' . $name, '\\'));
                    $classes[$alias] = $name;
                    $j += $tokens[$j + 1][0] === T_AS ? 2 : 0;
                }
            }
            for ($k = $i; $k <= $j; $k++) {
                $taken[$k] = true;
            }
            $i = $j;
        }
        return [$functions, $constants, $classes, $taken];
    }

    // ------------------------------------------------------------------ imports

    /**
     * The imports of every namespaced source (docs/ARCHITECTURE.md: "Each internal file imports the PHP functions
     * and constants it uses"), in the
     * artifact's form: a function called without a receiver is imported with "use function", a constant named
     * in capitals with "use const", and nothing is imported that the file doesn't call or name. (A call on a
     * "// @test" line needs no import: the artifact would hold one it doesn't use.)
     * @return string[] findings
     */
    private static function importFindings(array $sources): array
    {
        $found = [];
        foreach ($sources as $path => $code) {
            if (preg_match('/^namespace [\w\\\\]+;$/m', $code) !== 1) {
                continue;
            }
            $tokens = self::tokens(self::form($code, false));
            [$functions, $constants, $classes, $taken] = self::imports($tokens);
            $called = [];
            $named = [];
            $classNames = [];
            foreach ($tokens as $i => [$id, $text, $line]) {
                if (isset($taken[$i])) {
                    continue;
                }
                $previous = $tokens[$i - 1] ?? [null, '', 0];
                $next = $tokens[$i + 1] ?? [null, '', 0];
                if ($id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED) {
                    $classNames[(string)strtok(ltrim($text, '\\'), '\\')] = true;
                    if ($id === T_NAME_FULLY_QUALIFIED && $next[1] === '(' && $previous[0] !== T_NEW) {
                        $found[] = "$path:$line $text() is called by its full name (import it: use function)";
                    }
                    continue;
                }
                if ($id !== T_STRING) {
                    continue;
                }
                $classNames[$text] = true;
                $declared = $previous[0] === T_FUNCTION || ($previous[1] === '&' && ($tokens[$i - 2][0] ?? null) === T_FUNCTION);
                $member = in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_CONST, T_CLASS, T_NAMESPACE], true);
                if ($declared || $member) {
                    continue;
                }
                if ($next[1] === '(') {
                    $called[$text] = $called[$text] ?? $line;
                } elseif ($next[0] !== T_DOUBLE_COLON && preg_match('/^[A-Z][A-Z0-9_]*$/', $text) === 1
                        && !($next[1] === ':' && in_array($previous[1], ['(', ','], true))) { // (a named argument is no constant)
                    $named[$text] = $named[$text] ?? $line;
                }
            }
            foreach (array_diff_key($called, $functions) as $name => $line) {
                $found[] = "$path:$line $name() is called and not imported (use function)";
            }
            foreach (array_diff_key($functions, $called) as $name => $line) {
                $found[] = "$path:$line function $name is imported and never called";
            }
            foreach (array_diff_key($named, $constants, array_flip(self::UNIMPORTED_CONSTANTS)) as $name => $line) {
                $found[] = "$path:$line constant $name is used and not imported (use const)";
            }
            foreach (array_diff_key($constants, $named) as $name => $line) {
                $found[] = "$path:$line constant $name is imported and never used";
            }
            foreach (array_diff_key($classes, $classNames) as $alias => $name) {
                $found[] = "$path class $name is imported and never named";
            }
        }
        return $found;
    }

    /** @test every engine class file imports exactly the built-in functions and constants it uses */
    public function everyClassFileImportsExactlyWhatItUses(): void
    {
        $sources = self::sources('src/Internal');
        $this->assertGreaterThan(40, count($sources));
        $this->assertSame([], self::importFindings($sources));
    }

    /** @test the rule finds a call without its import, an import without its call, and the same for constants and classes */
    public function theImportRuleFindsPlantedViolations(): void
    {
        $path = 'src/Internal/Planted/Planted.php';
        $code = "<?php\n\nnamespace noneDB\\Internal\\Planted;\n\nuse noneDB\\Internal\\Cache\\Runtime;\n\nuse function count;\n\nuse const PHP_INT_MAX;\n\n"
            . "final class Planted\n{\n    public function run(array \$items)\n    {\n        // body\n        return count(\$items) < PHP_INT_MAX ? Runtime::get() : null;\n    }\n}\n";
        $this->assertSame([], self::importFindings([$path => $code]));
        $plant = function (string $from, string $to) use ($code, $path): array {
            $this->assertSame(1, substr_count($code, $from), $from);
            return self::importFindings([$path => str_replace($from, $to, $code)]);
        };
        $body = "        // body\n";
        $this->assertSame(["$path:15 strrev() is called and not imported (use function)"], $plant($body, "        \$planted = strrev('abc');\n"));
        $this->assertSame(["$path:7 function array_flip is imported and never called"], $plant('use function count;', 'use function array_flip, count;'));
        $this->assertSame(["$path:15 constant PHP_INT_MIN is used and not imported (use const)"], $plant($body, "        \$planted = PHP_INT_MIN;\n"));
        $this->assertSame(["$path:9 constant PHP_INT_MIN is imported and never used"], $plant('use const PHP_INT_MAX;', 'use const PHP_INT_MAX, PHP_INT_MIN;'));
        $found = $plant($body, "        \$planted = \\strrev('abc');\n");
        $this->assertCount(1, $found);
        $this->assertStringContainsString('is called by its full name', $found[0]);
        $this->assertSame(["$path class noneDB\\Internal\\Core\\Kernel is imported and never named"], $plant('use noneDB\Internal\Cache\Runtime;', "use noneDB\\Internal\\Cache\\Runtime;\nuse noneDB\\Internal\\Core\\Kernel;"));
        // What needs no import: a method of that name, a call on a line of the test build, a named argument, a
        // constant of a class, a constant in a ternary (it is one, and imported)
        $this->assertSame([], $plant($body, "        \$planted = \$this->strrev('abc') . self::strrev('abc');\n"));
        $this->assertSame([], $plant($body, "        \$planted = strrev('abc'); // @test\n"));
        $this->assertSame([], $plant($body, "        \$planted = \$this->run(\$items, PRETTY: true) . self::LIMIT;\n"));
        $this->assertSame([], $plant($body, "        \$planted = \$items ? PHP_INT_MAX : 0;\n"));
        // The application's constant needs none
        $this->assertSame([], $plant($body, "        \$planted = NONEDB_DEV_MODE;\n"));
        $this->assertSame(["$path:15 defined() is called and not imported (use function)"], $plant($body, "        \$planted = defined('X');\n"));
    }

    // ------------------------------------------------------------------ parameters

    /**
     * Parameters a function never reads, in either form of a source: of a method or a function every parameter
     * counts; of a closure or an arrow function only those after its last parameter that is read (the ones
     * before it are the positions its caller fills). A body that calls func_get_args(), get_defined_vars() or
     * compact() is left out. The parameters of TEST_BUILD_PARAMETERS are read by the test build and by nothing
     * in the artifact: one of them that the artifact reads, or the test build doesn't, is a finding too.
     * @return string[] findings: "path:line name(): $parameter"
     */
    private static function parameterFindings(array $sources): array
    {
        $found = [];
        foreach ($sources as $path => $code) {
            foreach ([false, true] as $testBuild) {
                $listed = []; // "label: parameter" of TEST_BUILD_PARAMETERS seen unread in the artifact's form
                $tokens = self::tokens(self::form($code, $testBuild));
                $class = self::classOf($tokens);
                for ($i = 0, $n = count($tokens); $i < $n; $i++) {
                    [$id, , $line] = $tokens[$i];
                    if (($id !== T_FUNCTION && $id !== T_FN) || ($tokens[$i - 1][0] ?? null) === T_USE) {
                        continue;
                    }
                    $name = null;
                    for ($j = $i + 1; $tokens[$j][1] !== '('; $j++) {
                        $name = $tokens[$j][0] === T_STRING ? $tokens[$j][1] : $name;
                    }
                    // The parameters (a promoted constructor parameter is a property: read by definition)
                    $parameters = [];
                    $promoted = false;
                    for ($depth = 0; $j < $n; $j++) {
                        $t = $tokens[$j];
                        if ($t[1] === '(' || $t[1] === '[') {
                            $depth++;
                        } elseif ($t[1] === ')' || $t[1] === ']') {
                            if (--$depth === 0) {
                                break;
                            }
                        } elseif ($depth === 1 && in_array($t[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE], true)) {
                            $promoted = true;
                        } elseif ($depth === 1 && $t[1] === ',') {
                            $promoted = false;
                        } elseif ($depth === 1 && $t[0] === T_VARIABLE && !$promoted) {
                            $parameters[] = $t[1];
                        }
                    }
                    // The body: the block of a function (none: an abstract method), the expression of an arrow function
                    $body = [];
                    if ($id === T_FN) {
                        while ($tokens[$j][0] !== T_DOUBLE_ARROW) {
                            $j++;
                        }
                        for ($depth = 0, $j++; $j < $n; $j++) {
                            $t = $tokens[$j][1];
                            if ($t === '(' || $t === '[' || $t === '{') {
                                $depth++;
                            } elseif ($t === ')' || $t === ']' || $t === '}') {
                                if (--$depth < 0) {
                                    break;
                                }
                            } elseif (($t === ',' || $t === ';') && $depth === 0) {
                                break;
                            }
                            $body[] = $tokens[$j];
                        }
                    } else {
                        for ($j++; $tokens[$j][1] !== '{' && $tokens[$j][1] !== ';'; $j++) {
                        }
                        if ($tokens[$j][1] === ';') {
                            continue;
                        }
                        for ($depth = 0; $j < $n; $j++) {
                            $t = $tokens[$j];
                            if ($t[1] === '{' || $t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                                $depth++;
                            } elseif ($t[1] === '}' && --$depth === 0) {
                                break;
                            }
                            $body[] = $t;
                        }
                    }
                    $read = [];
                    $all = false;
                    foreach ($body as $t) {
                        if ($t[0] === T_VARIABLE) {
                            $read[$t[1]] = true;
                        } elseif ($t[0] === T_STRING && in_array(strtolower($t[1]), ['func_get_args', 'get_defined_vars', 'compact'], true)) {
                            $all = true;
                        }
                    }
                    if ($all) {
                        continue;
                    }
                    $unread = array_values(array_filter($parameters, function ($parameter) use ($read) {
                        return !isset($read[$parameter]);
                    }));
                    if ($name === null) {
                        // A closure: only the parameters after the last one it reads
                        $last = -1;
                        foreach ($parameters as $at => $parameter) {
                            $last = isset($read[$parameter]) ? $at : $last;
                        }
                        $unread = array_slice($parameters, $last + 1);
                    }
                    $label = $name === null ? '{closure}' : ($class === null ? $name : $class . '::' . $name);
                    foreach (array_diff($unread, self::SIGNATURE_PARAMETERS[$label] ?? []) as $parameter) {
                        if (!$testBuild && in_array($parameter, self::TEST_BUILD_PARAMETERS[$label] ?? [], true)) {
                            $listed["$label: $parameter"] = true;
                            continue;
                        }
                        $found["$path:$line $label(): $parameter"] = true;
                    }
                    if (!$testBuild) {
                        foreach (array_intersect($parameters, self::TEST_BUILD_PARAMETERS[$label] ?? []) as $parameter) {
                            if (!isset($listed["$label: $parameter"])) {
                                $found["$path:$line $label(): $parameter is read by the artifact (TEST_BUILD_PARAMETERS says by the test build only)"] = true;
                            }
                        }
                    }
                }
            }
        }
        return array_keys($found);
    }

    /** @test no function of the engine or of the migration tool has a parameter it never reads */
    public function everyParameterIsRead(): void
    {
        $sources = self::sources('src', 'migrate');
        $this->assertGreaterThan(70, count($sources));
        $this->assertSame([], self::parameterFindings($sources));
    }

    /** @test the rule finds an unread parameter of a method, of a closure and of an arrow function */
    public function theParameterRuleFindsPlantedViolations(): void
    {
        $code = "<?php\nnamespace noneDB\\Internal\\Planted;\nfinal class Planted\n{\n"
            . "    public function used(\$a, array \$b = [], &\$c = null)\n    {\n        \$c = \$a + count(\$b);\n    }\n"
            . "    public function unused(\$a, \$b)\n    {\n        return \$b;\n    }\n"
            . "    public function closures(array \$list)\n    {\n"
            . "        usort(\$list, function (\$x, \$y) {\n            return \$y;\n        });\n"
            . "        array_map(function (\$x, \$y) {\n            return \$x;\n        }, \$list, \$list);\n"
            . "        return array_map(fn (\$x, \$y) => 1, \$list, \$list);\n    }\n"
            . "    public function __construct(private \$kept, \$dropped)\n    {\n    }\n"
            . "    public function all(\$a, \$b)\n    {\n        return func_get_args();\n    }\n"
            . "    abstract public function none(\$a);\n"
            . "    public function seam(\$a, \$b) // @prod\n    public function seam(\$a, \$b, \$c) // @test\n    {\n        return \$a . \$b;\n    }\n"
            . "}\n";
        $this->assertSame([
            'planted.php:9 noneDB\Internal\Planted\Planted::unused(): $a',
            'planted.php:18 {closure}(): $y',
            'planted.php:21 {closure}(): $x',
            'planted.php:21 {closure}(): $y',
            'planted.php:23 noneDB\Internal\Planted\Planted::__construct(): $dropped',
            'planted.php:32 noneDB\Internal\Planted\Planted::seam(): $c',
        ], self::parameterFindings(['planted.php' => $code]));
        // A parameter listed as the test build's: no finding while only a line of the test build reads it; one when
        // the artifact reads it too (the list is wrong then), one when nothing reads it
        $path = 'src/Internal/Durability/FileIO.php';
        $real = (string)file_get_contents(self::root() . '/' . $path);
        $this->assertSame([], self::parameterFindings([$path => $real]));
        $hook = '            $n = $this->writeFn !== null ? ($this->writeFn)($fp, $chunk, $path) : fwrite($fp, $chunk); // @test';
        $this->assertSame(1, substr_count($real, $hook));
        $found = self::parameterFindings([$path => str_replace($hook, $hook . "\n            \$planted = \$path;", $real)]);
        $this->assertCount(1, $found);
        $this->assertStringEndsWith('FileIO::writeAll(): $path is read by the artifact (TEST_BUILD_PARAMETERS says by the test build only)', $found[0]);
        $found = self::parameterFindings([$path => str_replace($hook, '            $n = fwrite($fp, $chunk); // @test', $real)]);
        $this->assertCount(1, $found);
        $this->assertStringEndsWith('FileIO::writeAll(): $path', $found[0]);
    }

    // ------------------------------------------------------------------ callers

    /** The services of an instance: kernel property => full class name (Kernel::SERVICES, read from its text) */
    private static function services(array $sources): array
    {
        $services = [];
        if (preg_match('/const SERVICES = \[(.*?)\];/s', $sources['src/Internal/Core/Kernel.php'] ?? '', $m) === 1) {
            preg_match_all('/\'(\w+)\' => \\\\([\w\\\\]+)::class/', $m[1], $all, PREG_SET_ORDER);
            foreach ($all as [, $property, $class]) {
                $services[$property] = $class;
            }
        }
        return $services;
    }

    /**
     * The methods of the sources that nothing in them calls, in either form of the sources. A call counts for
     * the class its receiver names: $this, self and static (the class itself), a class name, a service handle
     * ("->locks->name(": the class of that service, Kernel::SERVICES), "->k->" (the kernel), "->rt->" (the
     * runtime); a call whose receiver is anything else (a variable, the result of a call) counts for every class
     * that has a method of that name; so does a callable array ([$this, 'name'], [self::class, 'name']). A call
     * inside the method itself is none. Not asked for: magic methods, and the public methods of the public
     * classes noneDB and noneDBQuery, which the application calls.
     * @param array $sources the sources whose methods are checked
     * @param array $callers more sources whose calls count (the migration tool calls the engine)
     * @return string[] findings: "path:line Class::method()"
     */
    private static function callerFindings(array $sources, array $callers = []): array
    {
        $services = self::services($sources + $callers);
        $found = [];
        foreach ([false, true] as $testBuild) {
            $methods = []; // class => name => [path, line, public]
            $calls = [];   // class ('' when unknown) => name => true
            foreach ($sources + $callers as $path => $code) {
                $tokens = self::tokens(self::form($code, $testBuild));
                $class = self::classOf($tokens);
                [, , $imported] = self::imports($tokens);
                $namespace = $class === null || strrpos($class, '\\') === false ? '' : substr($class, 0, (int)strrpos($class, '\\') + 1);
                $resolve = function (array $token) use ($class, $imported, $namespace): string {
                    $name = $token[1];
                    if ($name === 'self' || $name === 'static') {
                        return (string)$class;
                    }
                    if ($token[0] === T_NAME_FULLY_QUALIFIED) {
                        return ltrim($name, '\\');
                    }
                    $first = (string)strtok($name, '\\');
                    return isset($imported[$first]) ? $imported[$first] . substr($name, strlen($first)) : $namespace . $name;
                };
                $method = null;      // the method the tokens are in
                $methodDepth = null;
                $depth = 0;
                foreach ($tokens as $i => [$id, $text, $line]) {
                    if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                        $depth++;
                        continue;
                    }
                    if ($text === '}') {
                        if (--$depth === $methodDepth) {
                            $method = null;
                            $methodDepth = null;
                        }
                        continue;
                    }
                    $previous = $tokens[$i - 1] ?? [null, '', 0];
                    $next = $tokens[$i + 1] ?? [null, '', 0];
                    if ($id === T_FUNCTION && $method === null && $class !== null && $previous[0] !== T_USE) {
                        $at = $next[1] === '&' ? $i + 2 : $i + 1;
                        if ($tokens[$at][0] === T_STRING) {
                            $visibility = 'public';
                            for ($k = $i - 1; $k >= 0 && in_array($tokens[$k][0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT], true); $k--) {
                                $visibility = in_array($tokens[$k][0], [T_PROTECTED, T_PRIVATE], true) ? 'private' : $visibility;
                            }
                            $method = $tokens[$at][1];
                            $methodDepth = $depth;
                            if (isset($sources[$path])) {
                                $methods[$class][$method] = [$path, $line, $visibility === 'public'];
                            }
                        }
                        continue;
                    }
                    if ($id === T_CONSTANT_ENCAPSED_STRING && $previous[1] === ',' && $next[1] === ']') {
                        // [$this, 'name'], [self::class, 'name'], [Name::class, 'name']
                        $name = substr($text, 1, -1);
                        if ($tokens[$i - 2][1] === '$this') {
                            $calls[(string)$class][$name] = true;
                        } elseif ($tokens[$i - 2][0] === T_CLASS && $tokens[$i - 3][0] === T_DOUBLE_COLON) {
                            $calls[$resolve($tokens[$i - 4])][$name] = true;
                        }
                        continue;
                    }
                    if ($id !== T_STRING || $next[1] !== '(') {
                        continue;
                    }
                    $receiver = null;
                    if ($previous[0] === T_OBJECT_OPERATOR || $previous[0] === T_NULLSAFE_OBJECT_OPERATOR) {
                        $before = $tokens[$i - 2] ?? [null, '', 0];
                        $arrow = in_array($tokens[$i - 3][0] ?? null, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);
                        if ($before[1] === '$this') {
                            $receiver = (string)$class;
                        } elseif ($before[0] === T_STRING && $arrow && isset($services[$before[1]])) {
                            $receiver = $services[$before[1]];
                        } elseif ($before[0] === T_STRING && $arrow && $before[1] === 'k') {
                            $receiver = 'noneDB\Internal\Core\Kernel';
                        } elseif ($before[0] === T_STRING && $arrow && $before[1] === 'rt') {
                            $receiver = 'noneDB\Internal\Cache\Runtime';
                        } else {
                            $receiver = '';
                        }
                    } elseif ($previous[0] === T_DOUBLE_COLON) {
                        $before = $tokens[$i - 2] ?? [null, '', 0];
                        $receiver = in_array($before[0], [T_STRING, T_STATIC, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && $before[1] !== 'parent' ? $resolve($before) : '';
                    }
                    if ($receiver !== null && !($receiver === (string)$class && $text === $method)) {
                        $calls[$receiver][$text] = true;
                    }
                }
            }
            foreach ($methods as $class => $list) {
                foreach ($list as $name => [$path, $line, $public]) {
                    if (strncmp($name, '__', 2) === 0 || ($public && ($class === 'noneDB' || $class === 'noneDBQuery'))
                            || isset($calls[$class][$name]) || isset($calls[''][$name])) {
                        continue;
                    }
                    $found["$path:$line $class::$name()"] = true;
                }
            }
        }
        ksort($found);
        return array_keys($found);
    }

    /** @test every method of the engine is called by the engine (or by the migration tool, which uses its helpers) */
    public function everyMethodOfTheEngineHasACaller(): void
    {
        $engine = self::sources('src');
        $this->assertGreaterThan(60, count($engine));
        $this->assertGreaterThan(40, count(self::services($engine)), 'the services are read from the kernel');
        $this->assertSame([], self::callerFindings($engine, self::sources('migrate')));
    }

    /** @test every method of the migration tool is called by the tool */
    public function everyMethodOfTheMigrationToolHasACaller(): void
    {
        $tool = self::sources('migrate');
        $this->assertGreaterThan(10, count($tool));
        $this->assertSame([], self::callerFindings($tool));
    }

    /** @test the rule finds a method nothing calls, and tells the classes of two methods of one name apart */
    public function theCallerRuleFindsPlantedViolations(): void
    {
        // A few sources are enough (and quick): what the rule finds in them as they are is taken off each result
        $engine = array_intersect_key(self::sources('src'), array_flip(['src/Internal/Core/Kernel.php', 'src/Internal/Storage/Writer.php',
            'src/Internal/Storage/Segments.php', 'src/noneDB/Facade.php']));
        $this->assertCount(4, $engine);
        $before = self::callerFindings($engine);
        $this->assertNotContains('src/Internal/Storage/Segments.php', array_map(function ($finding) {
            return strtok($finding, ':');
        }, array_filter($before, function ($finding) {
            return substr($finding, -12) === '::dbExists()';
        })), 'Segments::dbExists() is called by the writer');
        $path = 'src/Internal/Storage/Writer.php';
        $end = "\n}\n";
        $this->assertStringEndsWith($end, $engine[$path]);
        $plant = function (string $method, array $more = []) use ($engine, $path, $end, $before): array {
            $sources = $more + $engine;
            $sources[$path] = substr($engine[$path], 0, -strlen($end)) . "\n\n" . $method . $end;
            return array_values(array_diff(self::callerFindings($sources), $before));
        };
        $line = substr_count($engine[$path], "\n") + 1;
        // A method nothing calls
        $this->assertSame(["$path:$line noneDB\\Internal\\Storage\\Writer::plantedMethod()"], $plant("    public function plantedMethod()\n    {\n        return 1;\n    }"));
        // ... that calls itself only
        $this->assertSame(["$path:$line noneDB\\Internal\\Storage\\Writer::plantedMethod()"], $plant("    public function plantedMethod(\$n)\n    {\n        return \$n > 0 ? \$this->plantedMethod(\$n - 1) : 0;\n    }"));
        // ... whose only caller is on a line of the test build (the artifact has the method and no call of it)
        $this->assertSame(["$path:$line noneDB\\Internal\\Storage\\Writer::plantedMethod()"], $plant("    public function plantedMethod()\n    {\n        return 1;\n    }\n\n    public function plantedCaller()\n    {\n        \$this->plantedMethod(); // @test\n        return \$this->plantedOther();\n    }\n\n    public function plantedOther()\n    {\n        return \$this->plantedCaller();\n    }"));
        // ... of a name another class has and calls on itself: Segments::dbExists() is called, Writer::dbExists() is not
        $this->assertSame(["$path:$line noneDB\\Internal\\Storage\\Writer::dbExists()"], $plant("    public function dbExists()\n    {\n        return 1;\n    }"));
        // Called through the handle of its service by another class: no finding (but the caller, which nothing calls)
        $caller = "<?php\nnamespace noneDB\\Internal\\Planted;\nfinal class Planted\n{\n    public function run()\n    {\n        \$this->writer->plantedMethod();\n        return self::run();\n    }\n}\n";
        $this->assertSame(['src/Internal/Planted/Planted.php:5 noneDB\Internal\Planted\Planted::run()'], $plant("    public function plantedMethod()\n    {\n        return 1;\n    }", ['src/Internal/Planted/Planted.php' => $caller]));
        // ... through a variable: the receiver is not known, the name counts for every class
        $caller = str_replace('$this->writer->plantedMethod()', '$writer->plantedMethod()', $caller);
        $this->assertSame(['src/Internal/Planted/Planted.php:5 noneDB\Internal\Planted\Planted::run()'], $plant("    public function plantedMethod()\n    {\n        return 1;\n    }", ['src/Internal/Planted/Planted.php' => $caller]));
        // ... through the handle of another service: that is not this class's method
        $caller = str_replace('$writer->plantedMethod()', '$this->segments->plantedMethod()', $caller);
        $this->assertSame(['src/Internal/Planted/Planted.php:5 noneDB\Internal\Planted\Planted::run()', "$path:$line noneDB\\Internal\\Storage\\Writer::plantedMethod()"], $plant("    public function plantedMethod()\n    {\n        return 1;\n    }", ['src/Internal/Planted/Planted.php' => $caller]));
        // Named as a callable, called statically by its class name: no finding
        $this->assertSame([], $plant("    public function plantedMethod()\n    {\n        return array_map([\$this, 'plantedOther'], [Writer::plantedStatic()]);\n    }\n\n    private function plantedOther()\n    {\n        return \$this->plantedMethod();\n    }\n\n    private static function plantedStatic()\n    {\n        return 1;\n    }"));
        // A private method of a public class needs a caller; a public one is the application's
        $facade = 'src/noneDB/Facade.php';
        $this->assertStringEndsWith($end, $engine[$facade]);
        $sources = $engine;
        $sources[$facade] = substr($engine[$facade], 0, -strlen($end)) . "\n\n    public function plantedPublic()\n    {\n    }\n\n    private function plantedPrivate()\n    {\n    }" . $end;
        $found = array_values(array_diff(self::callerFindings($sources), $before));
        $this->assertCount(1, $found);
        $this->assertStringEndsWith('noneDB::plantedPrivate()', $found[0]);
    }

    // ------------------------------------------------------------------ service handles

    /**
     * The handles of every service (a class with unbind(); docs/ARCHITECTURE.md "Services"): the properties its
     * constructor unsets (so that the first use binds them, __get) are exactly the services it calls
     * ("$this->name->"), and exactly what unbind() sets to null besides what the constructor keeps (the kernel
     * and the runtime); a value bound by reference in bind() is no handle, and is used somewhere else in the
     * class.
     * @return string[] findings
     */
    private static function handleFindings(array $sources): array
    {
        $services = self::services($sources);
        $found = [];
        foreach ($sources as $path => $code) {
            $tokens = self::tokens(self::form($code, true));
            $class = self::classOf($tokens);
            $in = null;       // the method the tokens are in
            $inDepth = null;
            $depth = 0;
            $unset = [];
            $nulled = [];
            $bound = [];
            $called = [];
            $read = [];
            $kept = [];
            $hasUnbind = false;
            foreach ($tokens as $i => [$id, $text, $line]) {
                if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $depth++;
                    continue;
                }
                if ($text === '}') {
                    if (--$depth === $inDepth) {
                        $in = null;
                        $inDepth = null;
                    }
                    continue;
                }
                if ($id === T_FUNCTION && $in === null && $tokens[$i + 1][0] === T_STRING && ($tokens[$i - 1][0] ?? null) !== T_USE) {
                    $in = $tokens[$i + 1][1];
                    $inDepth = $depth;
                    $hasUnbind = $hasUnbind || $in === 'unbind';
                    continue;
                }
                if ($text !== '$this' || !in_array($tokens[$i + 1][0] ?? null, [T_OBJECT_OPERATOR], true) || $tokens[$i + 2][0] !== T_STRING) {
                    continue;
                }
                $name = $tokens[$i + 2][1];
                $after = $tokens[$i + 3] ?? [null, '', 0];
                if ($in === '__construct' && $depth > $inDepth) {
                    // unset($this->a, $this->b): inside the parentheses of an unset
                    for ($k = $i - 1; $k >= 0 && $tokens[$k][1] !== ';' && $tokens[$k][1] !== '{'; $k--) {
                        if ($tokens[$k][0] === T_UNSET) {
                            $unset[$name] = $line;
                            continue 2;
                        }
                    }
                    if ($after[1] === '=') {
                        $kept[$name] = $line; // the kernel, the runtime
                        continue;
                    }
                }
                if ($in === 'unbind') {
                    if ($after[1] === '=' && strtolower($tokens[$i + 4][1] ?? '') === 'null') {
                        $nulled[$name] = $line;
                    }
                    continue;
                }
                if ($in === 'bind' && $after[1] === '=' && ($tokens[$i + 4][1] ?? '') === '&') {
                    $bound[$name] = $line;
                    continue;
                }
                if (in_array($after[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) && isset($services[$name]) && !isset($bound[$name])) {
                    $called[$name] = $called[$name] ?? $line;
                }
                $read[$name] = true;
            }
            if (!$hasUnbind || $class === null || !in_array($class, $services, true)) {
                continue;
            }
            $short = substr($class, (int)strrpos($class, '\\') + 1);
            foreach (array_diff_key($called, $unset) as $name => $line) {
                $found[] = "$path:$line $short uses the service '$name' and its constructor doesn't unset the handle";
            }
            foreach (array_diff_key($unset, $called) as $name => $line) {
                $found[] = "$path:$line $short unsets the handle '$name' and never calls the service";
            }
            foreach (array_diff_key($unset, $nulled) as $name => $line) {
                $found[] = "$path:$line $short unsets the handle '$name' and unbind() doesn't drop it";
            }
            foreach (array_diff_key($nulled, $unset, $kept) as $name => $line) {
                $found[] = "$path:$line $short::unbind() drops '$name', which is no handle of its constructor";
            }
            foreach (array_diff_key($kept, $nulled) as $name => $line) {
                $found[] = "$path:$line $short::unbind() doesn't drop '$name'";
            }
            foreach (array_intersect_key($bound, $unset) as $name => $line) {
                $found[] = "$path:$line $short binds '$name' by reference and unsets it as a handle";
            }
            foreach (array_diff_key($bound, $read) as $name => $line) {
                $found[] = "$path:$line $short binds '$name' and never uses it";
            }
        }
        return $found;
    }

    /** @test the handles a service unsets are the services it calls and what unbind() drops; every bound value is used */
    public function serviceHandlesAreExactlyTheServicesUsed(): void
    {
        $sources = self::sources('src/Internal');
        $this->assertSame([], self::handleFindings($sources));
    }

    /** @test the rule finds a handle that is not used, not unset or not dropped, and a bound value nothing reads */
    public function theHandleRuleFindsPlantedViolations(): void
    {
        $kernel = "<?php\nnamespace noneDB\\Internal\\Core;\nfinal class Kernel\n{\n    public const SERVICES = [\n"
            . "        'planted' => \\noneDB\\Internal\\Planted\\Planted::class,\n        'locks' => \\noneDB\\Internal\\Planted\\Locks::class,\n"
            . "        'segments' => \\noneDB\\Internal\\Planted\\Segments::class,\n    ];\n}\n";
        $path = 'src/Internal/Planted/Planted.php';
        $code = "<?php\nnamespace noneDB\\Internal\\Planted;\nfinal class Planted\n{\n    private \$k;\n    private \$rt;\n    private \$limit;\n    private \$segments;\n"
            . "    public function __construct(\$k)\n    {\n        \$this->k = \$k;\n        \$this->rt = \$k->rt;\n        unset(\$this->segments);\n    }\n"
            . "    public function bind(): void\n    {\n        \$this->limit = &\$this->k->limit;\n    }\n"
            . "    public function __get(string \$name)\n    {\n        return \$this->\$name = \$this->k->\$name;\n    }\n"
            . "    public function unbind(): void\n    {\n        \$this->segments = null;\n        \$this->k = null;\n        \$this->rt = null;\n    }\n"
            . "    public function run(\$dbname)\n    {\n        // body\n        return \$this->segments->dbExists(\$dbname) ? \$this->limit : 0;\n    }\n}\n";
        $this->assertSame([], self::handleFindings([$path => $code, 'src/Internal/Core/Kernel.php' => $kernel]));
        $plant = function (string $from, string $to) use ($code, $kernel, $path): array {
            $this->assertSame(1, substr_count($code, $from), $from);
            return self::handleFindings([$path => str_replace($from, $to, $code), 'src/Internal/Core/Kernel.php' => $kernel]);
        };
        // A service called without a handle
        $this->assertSame(["$path:31 Planted uses the service 'locks' and its constructor doesn't unset the handle"], $plant("        // body\n", "        \$this->locks->getLockPath(\$dbname);\n"));
        // A handle nothing calls, and one unbind() forgets
        $this->assertSame([
            "$path:13 Planted unsets the handle 'locks' and never calls the service",
            "$path:13 Planted unsets the handle 'locks' and unbind() doesn't drop it",
        ], $plant('unset($this->segments);', 'unset($this->segments, $this->locks);'));
        // unbind() drops what is no handle; unbind() forgets the kernel
        $this->assertSame(["$path:26 Planted::unbind() drops 'locks', which is no handle of its constructor"], $plant("        \$this->segments = null;\n", "        \$this->segments = null;\n        \$this->locks = null;\n"));
        $this->assertSame(["$path:11 Planted::unbind() doesn't drop 'k'"], $plant("        \$this->k = null;\n", ''));
        // A value bound and never used; a name that is bound and unset as a handle
        $this->assertSame(["$path:18 Planted binds 'planted' and never uses it"], $plant("        \$this->limit = &\$this->k->limit;\n", "        \$this->limit = &\$this->k->limit;\n        \$this->planted = &\$this->k->devMode;\n"));
        $found = $plant("        \$this->limit = &\$this->k->limit;\n", "        \$this->limit = &\$this->k->limit;\n        \$this->segments = &\$this->k->segmentsValue;\n");
        $this->assertContains("$path:18 Planted binds 'segments' by reference and unsets it as a handle", $found);
        // A class that is no service of the kernel is not asked
        $this->assertSame([], self::handleFindings(['src/Internal/Planted/Other.php' => str_replace(['class Planted', 'unset($this->segments);'], ['class Other', ''], $code), 'src/Internal/Core/Kernel.php' => $kernel]));
    }

    /**
     * bind() and Kernel::linkCaches() (docs/ARCHITECTURE.md "Services", binding values): a body that reaches through
     * $this->k or $this->rt more than once takes it into a local first. Every "$this->k->name" of a function is one
     * more executed fetch and one more run-time cache slot of 24 bytes, which PHP gives the function at its first call:
     * a process's first operation makes a dozen services and binds a few hundred values (ledger "Cold lookups, second
     * look"). In the production form of the sources.
     * @return string[] findings
     */
    private static function bindFindings(array $sources): array
    {
        $found = [];
        foreach ($sources as $path => $code) {
            $tokens = self::tokens(self::form($code, false));
            $class = (string)self::classOf($tokens);
            $short = substr($class, (int)strrpos($class, '\\') + 1);
            $in = null;
            $inDepth = null;
            $depth = 0;
            $reach = [];
            foreach ($tokens as $i => [$id, $text, $line]) {
                if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $depth++;
                    continue;
                }
                if ($text === '}') {
                    if (--$depth === $inDepth) {
                        foreach ($reach as $name => $n) {
                            if ($n > 1) {
                                $found[] = "$path:{$in[1]} $short::{$in[0]}() reaches through \$this->$name $n times";
                            }
                        }
                        $in = null;
                        $inDepth = null;
                        $reach = [];
                    }
                    continue;
                }
                if ($id === T_FUNCTION && $in === null && in_array($tokens[$i + 1][1] ?? '', ['bind', 'linkCaches'], true)) {
                    $in = [$tokens[$i + 1][1], $line];
                    $inDepth = $depth;
                    continue;
                }
                if ($in !== null && $text === '$this' && ($tokens[$i + 1][0] ?? null) === T_OBJECT_OPERATOR
                    && in_array($tokens[$i + 2][1] ?? '', ['k', 'rt'], true) && ($tokens[$i + 3][0] ?? null) === T_OBJECT_OPERATOR) {
                    $reach[$tokens[$i + 2][1]] = ($reach[$tokens[$i + 2][1]] ?? 0) + 1;
                }
            }
        }
        return $found;
    }

    /** @test bind() and linkCaches() take the kernel and the runtime into a local before they bind two values of one */
    public function bindingsReachThroughTheKernelOnce(): void
    {
        $this->assertSame([], self::bindFindings(self::sources('src/Internal')));
    }

    /** @test the rule finds a bind() that reaches through the kernel twice, and counts a test-only line in neither build */
    public function theBindRuleFindsPlantedViolations(): void
    {
        $path = 'src/Internal/Planted/Planted.php';
        $code = "<?php\nnamespace noneDB\\Internal\\Planted;\nfinal class Planted\n{\n"
            . "    public function bind(): void\n    {\n        \$k = \$this->k;\n        \$this->a = &\$k->a;\n        \$this->b = &\$k->b;\n"
            . "        \$this->c = &\$this->rt->c;\n        \$this->d = &\$this->rt->d; // @test\n    }\n"
            . "    public function run()\n    {\n        return \$this->k->a + \$this->k->b;\n    }\n}\n";
        $this->assertSame([], self::bindFindings([$path => $code]));
        $this->assertSame(
            ["$path:5 Planted::bind() reaches through \$this->k 2 times"],
            self::bindFindings([$path => str_replace("        \$this->b = &\$k->b;\n", "        \$this->b = &\$this->k->b;\n        \$this->e = &\$this->k->e;\n", $code)])
        );
        $this->assertSame(
            ["$path:5 Planted::bind() reaches through \$this->rt 2 times"],
            self::bindFindings([$path => str_replace(' // @test', '', $code)])
        );
        $linked = str_replace('function bind()', 'function linkCaches()', str_replace(' // @test', '', $code));
        $this->assertSame(["$path:5 Planted::linkCaches() reaches through \$this->rt 2 times"], self::bindFindings([$path => $linked]));
    }

    // ------------------------------------------------------------------ error suppression

    /**
     * Every "@" of the sources, in either form: it stands before a call of a function of SUPPRESSED (never before
     * a variable, a method call or an include), and the value of the call is read unless the function is one of
     * SUPPRESSED_UNREAD.
     * @return string[] findings
     */
    private static function suppressionFindings(array $sources): array
    {
        $found = [];
        foreach ($sources as $path => $code) {
            foreach ([false, true] as $testBuild) {
                $tokens = self::tokens(self::form($code, $testBuild));
                foreach ($tokens as $i => [$id, $text, $line]) {
                    if ($id !== null || $text !== '@') {
                        continue;
                    }
                    $next = $tokens[$i + 1] ?? [null, '', 0];
                    if ($next[0] !== T_STRING || ($tokens[$i + 2][1] ?? '') !== '(' || !in_array($next[1], self::SUPPRESSED, true)) {
                        $found["$path:$line @ before " . $next[1] . ': only a call of ' . implode(', ', self::SUPPRESSED)] = true;
                        continue;
                    }
                    $previous = $tokens[$i - 1] ?? [null, ';', 0];
                    if (in_array($previous[1], [';', '{', '}'], true) && !in_array($next[1], self::SUPPRESSED_UNREAD, true)) {
                        $found["$path:$line @{$next[1]}() and its result is not read"] = true;
                    }
                }
            }
        }
        return array_keys($found);
    }

    /** @test errors are suppressed only for calls whose failure is their return value, and that value is read */
    public function errorsAreSuppressedOnlyWhereTheResultSaysIt(): void
    {
        $this->assertSame([], self::suppressionFindings(self::sources('src', 'migrate')));
        $this->assertSame([], array_values(array_diff(self::SUPPRESSED_UNREAD, self::SUPPRESSED)));
    }

    /** @test the rule finds an "@" before anything else, and a suppressed call whose result nobody reads */
    public function theSuppressionRuleFindsPlantedViolations(): void
    {
        $code = "<?php\nfunction planted(\$path, \$list)\n{\n"
            . "    \$a = @\$list['x'];\n"
            . "    \$b = @file(\$path);\n"
            . "    @mkdir(\$path);\n"
            . "    if (@mkdir(\$path)) {\n        @unlink(\$path);\n    }\n"
            . "    @rename(\$path, \$path . '.old'); // @test\n"
            . "    return @filesize(\$path);\n}\n";
        $found = self::suppressionFindings(['planted.php' => $code]);
        $this->assertCount(4, $found);
        $this->assertStringStartsWith('planted.php:4 @ before $list', $found[0]);
        $this->assertStringStartsWith('planted.php:5 @ before file', $found[1]);
        $this->assertSame('planted.php:6 @mkdir() and its result is not read', $found[2]);
        $this->assertSame('planted.php:10 @rename() and its result is not read', $found[3]);
    }

    // ------------------------------------------------------------------ build markers

    /**
     * A line marked "// @prod" is the artifact's form of a line of the test build (tools/build.php): the line
     * after it is marked "// @test". Nothing else may stand between the two forms of one statement.
     * @return string[] findings
     */
    private static function markerFindings(array $sources): array
    {
        $found = [];
        foreach ($sources as $path => $code) {
            $lines = explode("\n", $code);
            foreach ($lines as $n => $line) {
                if (preg_match('#//\s*@prod\s*$#', $line) === 1 && preg_match('#//\s*@test\s*$#', $lines[$n + 1] ?? '') !== 1) {
                    $found[] = "$path:" . ($n + 1) . ' a "// @prod" line without its "// @test" form on the next line';
                }
            }
        }
        return $found;
    }

    /** @test every "// @prod" line is followed by its test form */
    public function everyProductionFormHasItsTestFormBesideIt(): void
    {
        $sources = self::sources('src', 'migrate');
        $this->assertSame([], self::markerFindings($sources));
        $this->assertGreaterThan(15, substr_count(implode("\n", $sources), '// @prod'), 'the sources have such lines');
    }

    /** @test the rule finds a production form that stands alone */
    public function theMarkerRuleFindsPlantedViolations(): void
    {
        $code = "<?php\n\$a = 1; // @prod\n\$a = 2; // @test\n\$b = 1; // @prod\n\$c = 3;\n\$b = 2; // @test\n";
        $this->assertSame(['planted.php:4 a "// @prod" line without its "// @test" form on the next line'], self::markerFindings(['planted.php' => $code]));
    }
}
