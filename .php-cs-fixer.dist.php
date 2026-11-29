<?php

// The code style of the repository: PSR-12. vendor/bin/php-cs-fixer fix applies it, CI checks it (--dry-run).
// Imports stay grouped ("use function a, b, c;": each file imports the built-ins it uses) and in their order.
// A source whose "// @prod" line opens a block holds the production and the test form of that line one after the
// other (tools/build.php): it is not PHP by itself and the fixer can't read it. Those few files (FileIO, Sync,
// GeoJson) are kept in this style by hand: format them with each "// @prod" line turned into a comment.
$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/migrate', __DIR__ . '/tools', __DIR__ . '/tests', __DIR__ . '/examples'])
    ->exclude(['build', 'Migration/fixtures', 'db'])
    ->filter(function (SplFileInfo $file) {
        try {
            token_get_all((string)file_get_contents($file->getPathname()), TOKEN_PARSE);
            return true;
        } catch (ParseError $e) {
            return false;
        }
    })
    ->append([__FILE__])
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setFinder($finder)
    ->setRiskyAllowed(false)
    ->setUsingCache(false)
    ->setRules([
        '@PSR12' => true,
        'single_import_per_statement' => false,
        'ordered_imports' => false,
        // A doc block that documents no declaration is a comment (inline @var type hints stay)
        'phpdoc_to_comment' => ['ignored_tags' => ['var']],
    ]);
