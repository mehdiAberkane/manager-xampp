<?php

// PHP-CS-Fixer configuration (run by CI, see .github/workflows/ci.yml).
// PHP_EOL keeps each checkout's own line endings: CRLF on Windows (core.autocrlf), LF in CI.

$finder = PhpCsFixer\Finder::create()
    ->in(__DIR__)
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRules([
        '@PER-CS' => true,
    ])
    ->setLineEnding(PHP_EOL)
    ->setFinder($finder);
