<?php

namespace noneDB\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * noneDB.php is built from src/ by tools/build.php: the committed file must be the build
 */
class BuildTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    protected function setUp(): void
    {
        if (!is_dir(self::root() . '/src')) {
            $this->markTestSkipped('no src/ (installed package)');
        }
        require_once self::root() . '/tools/build.php';
    }

    /** @var string[] */
    private $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
    }

    private function removeDir(string $dir): void
    {
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = "$dir/$entry";
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /** A copy of src/ in a temporary directory, for broken variants */
    private function copyOfSrc(): string
    {
        $dir = sys_get_temp_dir() . '/nonedb_build_' . bin2hex(random_bytes(4));
        $this->tempDirs[] = $dir;
        $copy = function (string $from, string $to) use (&$copy) {
            mkdir($to, 0777, true);
            foreach (scandir($from) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    is_dir("$from/$entry") ? $copy("$from/$entry", "$to/$entry") : copy("$from/$entry", "$to/$entry");
                }
            }
        };
        $copy(self::root() . '/src', "$dir/src");
        return $dir;
    }

    /**
     * @test test seams (tools/build.php): a line ending in "// @test" and the lines of a "// @test-begin" …
     * "// @test-end" block exist only in the test build; a line ending in "// @prod" only in noneDB.php,
     * without its marker. Every other line is in both, in the same order.
     */
    public function testSeamsSplitTheTwoBuilds(): void
    {
        $source = implode("\n", [
            'a();',
            '$x = plain(); // @prod',
            '$x = hooked(); // @test',
            'b(); // a comment',
            '    // @test-begin',
            '    function seam() {}',
            '    // @test-end',
            'c(); //  @test  ',
            'd();',
        ]);
        $this->assertSame(implode("\n", ['a();', '$x = plain();', 'b(); // a comment', 'd();']), nonedb_build_variant($source, false, 'f'));
        $this->assertSame(implode("\n", ['a();', '$x = hooked(); // @test', 'b(); // a comment', '    // @test-begin', '    function seam() {}',
            '    // @test-end', 'c(); //  @test  ', 'd();']), nonedb_build_variant($source, true, 'f'));
        foreach (['nested' => "// @test-begin\n// @test-begin\n// @test-end\n// @test-end", 'end alone' => "x();\n// @test-end",
                  'never ended' => "// @test-begin\nx();"] as $label => $broken) {
            foreach ([false, true] as $test) {
                try {
                    nonedb_build_variant($broken, $test, 'f');
                    $this->fail("$label: accepted");
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('@test-', $e->getMessage(), $label);
                }
            }
        }
    }

    /**
     * @test comments of a class file (tools/build.php, "Comments"): each one becomes the newlines it spanned; one that
     * ends its line takes the spaces before it; one between two tokens of a line leaves one space; strings, heredocs,
     * nowdocs and attributes stay as they are. The expected text is written out by hand, line by line.
     */
    public function commentsBecomeTheirNewlines(): void
    {
        $source = implode("\n", [
            'class A',
            '{',
            '    /**',
            '     * Doc',
            '     */',
            '    #[\Attribute]',
            '    public function f($a) // ends the line',
            '    {',
            '        // a line of its own',
            '        # a hash comment',
            '        $s = "// not a comment /* nor this */ # nor this";',
            '        $h = <<<EOT',
            '        // in a heredoc {$a}',
            '        /* also */ # kept',
            '        EOT;',
            "        \$n = <<<'EOT'",
            '        # in a nowdoc',
            '        EOT;',
            '        $m = $a/* two',
            '           lines */+ 1; /* then */ $b = 2;',
            '        /* first */$k = f(/* x */ $m);',
            '        return/**/$m;',
            '    }',
            '} // the end',
        ]);
        $expected = implode("\n", [
            'class A',
            '{',
            '',
            '',
            '',
            '    #[\Attribute]',
            '    public function f($a)',
            '    {',
            '',
            '',
            '        $s = "// not a comment /* nor this */ # nor this";',
            '        $h = <<<EOT',
            '        // in a heredoc {$a}',
            '        /* also */ # kept',
            '        EOT;',
            "        \$n = <<<'EOT'",
            '        # in a nowdoc',
            '        EOT;',
            '        $m = $a',
            '+ 1;  $b = 2;',
            '        $k = f( $m);',
            '        return $m;',
            '    }',
            '}',
        ]);
        $stripped = nonedb_build_strip_comments($source);
        $this->assertSame($expected, $stripped);
        $this->assertSame(substr_count($source, "\n"), substr_count($stripped, "\n"), 'every line keeps its number');
        $this->assertSame(self::codeTokens("<?php\n" . $source), self::codeTokens("<?php\n" . $stripped), 'the same code');
        $this->assertSame("x();\n", nonedb_build_strip_comments("x(); /* last */\n"));
        $this->assertSame("x();", nonedb_build_strip_comments("x(); // last"));
        $this->assertSame("\$a =\n\n1;", nonedb_build_strip_comments("\$a = /* one\n two */\n1;"));
    }

    /** The tokens of PHP code without whitespace and comments: what PHP compiles */
    private static function codeTokens(string $code): array
    {
        $tokens = [];
        foreach (token_get_all($code) as $token) {
            if (!is_array($token)) {
                $tokens[] = $token;
            } elseif (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                $tokens[] = [token_name($token[0]), $token[1]];
            }
        }
        return $tokens;
    }

    /**
     * @test the two artifacts leave out the comments of their class files and nothing else (docs/OPERATIONS.md
     * "Memory to load the library"): block by block the same code and the same number of lines as the build with
     * comments, no comment in a noneDB\Internal or noneDB\Migrate block, the header and the global block (the public
     * classes' doc comments, the tool's command line entry) as they are; the line map is the same, php -l passes.
     * Its own process: it reads the tokens of four builds
     * @runInSeparateProcess
     */
    public function theArtifactsLeaveOutTheCommentsOfTheirClassFiles(): void
    {
        $artifacts = [
            'noneDB.php' => [nonedb_build(self::root(), false, true), nonedb_build(self::root())],
            'noneDB-migrate.php' => [nonedb_build_tool(self::root(), false, true), nonedb_build_tool(self::root())],
        ];
        foreach ($artifacts as $name => [$withComments, $build]) {
            $artifact = (string)file_get_contents(self::root() . "/$name");
            // === and a message: a diff of two builds would take PHPUnit minutes
            $this->assertTrue($build['code'] === $artifact, "$name is the build of its sources: run php tools/build.php");
            $this->assertSame($withComments['map'], $build['map'], "$name: the same line map");
            $this->assertSame(substr_count($withComments['code'], "\n"), substr_count($artifact, "\n"), "$name: the same lines");
            $this->assertLessThan(strlen($withComments['code']), strlen($artifact), $name);
            $blocks = preg_split('/^(?=namespace\b)/m', $artifact);
            $original = preg_split('/^(?=namespace\b)/m', $withComments['code']);
            $this->assertSame(count($original), count($blocks), $name);
            $internal = 0;
            $public = 0;
            foreach ($original as $i => $part) {
                $php = $i === 0 ? '' : "<?php\n";
                $this->assertSame(substr_count($part, "\n"), substr_count($blocks[$i], "\n"), "$name block $i: the same lines");
                $this->assertTrue(self::codeTokens($php . $part) === self::codeTokens($php . $blocks[$i]), "$name block $i: the same code");
                $comments = array_filter(token_get_all($php . $blocks[$i]), function ($token) {
                    return is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true);
                });
                if (preg_match('/\Anamespace noneDB\\\\(?:Internal|Migrate)\b/', $part)) {
                    $internal++;
                    $this->assertSame([], array_values($comments), "$name block $i: no comment");
                } else {
                    $public++;
                    $this->assertTrue($part === $blocks[$i], "$name block $i (header or global): as it is");
                }
            }
            $this->assertGreaterThan(10, $internal, $name);
            $this->assertSame(2, $public, "$name: the header and the global block");
            $process = proc_open([PHP_BINARY, '-l', self::root() . "/$name"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), $output);
        }
        // The header and the public doc comments are in the artifact; the test build keeps every comment
        $artifact = (string)file_get_contents(self::root() . '/noneDB.php');
        foreach (['Respect for Labour', "/**\n * Query Builder for noneDB - Fluent Interface", "class noneDBQuery {\n"] as $kept) {
            $this->assertStringContainsString($kept, $artifact, $kept);
        }
        $global = substr($artifact, (int)strrpos($artifact, "\nnamespace {\n"));
        $this->assertGreaterThan(100, substr_count($global, '/**'), 'the doc comments of the public methods');
        $this->assertSame(substr_count($global, '/**'), substr_count($artifact, '/**'), 'no doc comment outside the global block');
        $engine = $artifacts['noneDB.php'][0]['code'];
        $this->assertGreaterThan(substr_count($artifact, '/**'), substr_count($engine, '/**'));
        $this->assertGreaterThanOrEqual(substr_count($engine, '/**'), substr_count(nonedb_build(self::root(), true)['code'], '/**'), 'the test build has the comments');
        $tool = $artifacts['noneDB-migrate.php'][0]['code'];
        $this->assertGreaterThan(substr_count((string)file_get_contents(self::root() . '/noneDB-migrate.php'), '/**'), substr_count($tool, '/**'));
        $this->assertGreaterThanOrEqual(substr_count($tool, '/**'), substr_count(nonedb_build_tool(self::root(), true)['code'], '/**'), 'the test build of the tool has the comments');
    }

    /** @test the test build of src/ is valid PHP declaring the same classes, with the seams noneDB.php leaves out */
    public function theTestBuildHoldsTheSeams(): void
    {
        $test = nonedb_build(self::root(), true)['code']; // verified as the production build is
        $production = (string)file_get_contents(self::root() . '/noneDB.php');
        foreach (['faultHook', 'function fault(', 'writeFn', 'indexStats'] as $seam) {
            $this->assertStringContainsString($seam, $test, $seam);
            $this->assertStringNotContainsString($seam, $production, $seam);
        }
        $this->assertGreaterThan(substr_count($production, "\n"), substr_count($test, "\n"));
    }

    /** @test */
    public function noneDBphpIsTheBuildOfSrc(): void
    {
        $build = nonedb_build(self::root());
        $this->assertTrue(
            $build['code'] === file_get_contents(self::root() . '/noneDB.php'),
            'noneDB.php differs from the build of src/: run php tools/build.php'
        );
    }

    /** @test */
    public function everyModuleIsListedAndTheMapCoversTheClasses(): void
    {
        $build = nonedb_build(self::root());
        $listed = [];
        $previous = null;
        foreach ($build['map'] as [$class, $module, $first, $last]) {
            $listed[] = "$class/$module.php";
            $this->assertLessThanOrEqual($last, $first);
            if ($previous !== null && $previous[0] === $class) {
                $this->assertSame($previous[1] + 1, $first, "$class/$module follows the previous module");
            }
            $previous = [$class, $last];
        }
        $modules = [];
        foreach (['noneDB', 'noneDBQuery'] as $class) {
            foreach (glob(self::root() . "/src/$class/*.php") as $file) {
                $modules[] = "$class/" . basename($file);
            }
        }
        $classFiles = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/src/Internal', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $classFiles[] = str_replace('\\', '/', substr((string)$file, strlen(self::root() . '/src/')));
        }
        $manifest = require self::root() . '/src/manifest.php';
        $listedFiles = $manifest['files'];
        $listedModules = [];
        foreach ($build['map'] as [$class, $module]) {
            if (in_array($class, ['noneDB', 'noneDBQuery'], true)) {
                $listedModules[] = "$class/$module.php";
            }
        }
        sort($modules);
        sort($listedModules);
        sort($classFiles);
        sort($listedFiles);
        $this->assertSame($modules, $listedModules, 'every file in src/<class>/ is in the manifest, once');
        $this->assertSame($classFiles, $listedFiles, 'every file in src/Internal/ is in the manifest, once');
        $this->assertSame(count($listedFiles), count(array_unique($listedFiles)));
    }

    /** @test */
    public function checkModeAgreesWithTheFile(): void
    {
        $process = proc_open([PHP_BINARY, self::root() . '/tools/build.php', '--check'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $output);
    }

    /** @test */
    public function malformedModulesAreRejected(): void
    {
        $cases = [
            'CR line ends' => function (string $s) {
                return str_replace("\n", "\r\n", $s);
            },
            'wrong trait name' => function (string $s) {
                return str_replace("trait noneDBQuery_Chain\n", "trait noneDBQuery_Other\n", $s);
            },
            'text before the trait' => function (string $s) {
                return str_replace("trait noneDBQuery_Chain\n", "\$x = 1;\ntrait noneDBQuery_Chain\n", $s);
            },
            'unbalanced braces' => function (string $s) {
                return preg_replace('/\}\n\z/', "}\n}\n", $s);
            },
            'syntax error' => function (string $s) {
                return str_replace('public function where(', 'public function where(,', $s);
            },
            'a class in a body' => function (string $s) {
                return preg_replace('/\}\n\z/', "}\n}\nclass Extra {\n}\n", $s);
            },
        ];
        foreach ($cases as $name => $mutate) {
            $dir = $this->copyOfSrc();
            $file = "$dir/src/noneDBQuery/Chain.php";
            $before = (string)file_get_contents($file);
            $after = $mutate($before);
            $this->assertNotSame($before, $after, "$name: the mutation applies");
            file_put_contents($file, $after);
            // fail() outside the try: PHPUnit's failure is a RuntimeException too, and the catch would take it
            $refused = null;
            try {
                nonedb_build($dir);
            } catch (\RuntimeException $e) {
                $refused = $e;
            }
            $this->assertNotNull($refused, "$name: accepted");
            $this->assertNotSame('', $refused->getMessage(), $name);
        }
        $dir = $this->copyOfSrc();
        unlink("$dir/src/noneDBQuery/Chain.php");
        $this->expectException(\RuntimeException::class);
        nonedb_build($dir);
    }

    /** @test class files: one class named like the file, in a noneDB\Internal namespace, valid PHP */
    public function malformedClassFilesAreRejected(): void
    {
        $cases = [
            'CR line ends' => function (string $s) {
                return str_replace("\n", "\r\n", $s);
            },
            'another namespace' => function (string $s) {
                return str_replace('namespace noneDB\\Internal\\Query;', 'namespace Other;', $s);
            },
            'no namespace' => function (string $s) {
                return str_replace("namespace noneDB\\Internal\\Query;\n", '', $s);
            },
            'class named otherwise' => function (string $s) {
                return str_replace("final class Planner\n", "final class Planned\n", $s);
            },
            'a second class' => function (string $s) {
                return $s . "class Extra {\n}\n";
            },
            'a trait' => function (string $s) {
                return $s . "trait Extra {\n}\n";
            },
            'syntax error' => function (string $s) {
                return preg_replace('/public function (\w+)\(/', 'public function $1(,', $s, 1);
            },
        ];
        foreach ($cases as $name => $mutate) {
            $dir = $this->copyOfSrc();
            $file = "$dir/src/Internal/Query/Planner.php";
            $before = (string)file_get_contents($file);
            $after = $mutate($before);
            $this->assertNotSame($before, $after, "$name: the mutation applies");
            file_put_contents($file, $after);
            $refused = null;
            try {
                nonedb_build($dir);
            } catch (\RuntimeException $e) {
                $refused = $e;
            }
            $this->assertNotNull($refused, "$name: accepted");
            $this->assertNotSame('', $refused->getMessage(), $name);
        }
        $dir = $this->copyOfSrc();
        unlink("$dir/src/Internal/Query/Planner.php");
        $this->expectException(\RuntimeException::class);
        nonedb_build($dir);
    }
}
