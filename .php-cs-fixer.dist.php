<?php

// PHP-CS-Fixer configuration (run by CI, see .github/workflows/ci.yml).
// PHP files use LF everywhere (see .gitattributes), Windows checkouts included.

$finder = PhpCsFixer\Finder::create()
    ->in(__DIR__)
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRules([
        '@PER-CS' => true,
    ])
    ->setLineEnding("\n")
    ->setFinder($finder);
