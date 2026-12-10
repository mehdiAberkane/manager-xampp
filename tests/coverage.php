<?php

// Test coverage (MAN-16), without dependency: measured by the PCOV extension when it is loaded,
// as in CI (setup-php "coverage: pcov"). Locally, without PCOV, tests/run.php skips it.

/**
 * PHP files of the project measured by the report: the pages and vhosts.php, not the tests.
 *
 * @return array<string, string> label => absolute path
 */
function projectPhpFiles(string $root): array
{
    $files = [];
    foreach (glob($root . '/*.php') ?: [] as $path) {
        $files[basename($path)] = realpath($path) ?: $path;
    }
    ksort($files);
    return $files;
}

/**
 * Lines covered per file, from PCOV data (1 or more: executed, 0 or -1: not executed, -2: dead code).
 * A file the tests never loaded is absent from the data: loaded is false.
 *
 * @param array<string, array<int, int>> $raw path => [line => hits]
 * @param array<string, string> $files label => path
 * @return array<string, array{covered: int, total: int, loaded: bool}>
 */
function coverageByFile(array $raw, array $files): array
{
    $stats = [];
    foreach ($files as $label => $path) {
        $lines = $raw[$path] ?? null;
        $covered = 0;
        $total = 0;
        foreach ($lines ?? [] as $hits) {
            if ($hits === -2) {
                continue;
            }
            $total++;
            if ($hits > 0) {
                $covered++;
            }
        }
        $stats[$label] = ['covered' => $covered, 'total' => $total, 'loaded' => $lines !== null];
    }
    return $stats;
}

/**
 * Merges the coverage of several runs (this process and the page runs): a line is covered if one run executed it.
 *
 * @param array<string, array<int, int>> ...$sets
 * @return array<string, array<int, int>>
 */
function mergeCoverage(array ...$sets): array
{
    $merged = [];
    foreach ($sets as $set) {
        foreach ($set as $file => $lines) {
            foreach ($lines as $line => $hits) {
                $merged[$file][$line] = max($merged[$file][$line] ?? $hits, $hits);
            }
        }
    }
    return $merged;
}

function coveragePercent(int $covered, int $total): string
{
    return $total > 0 ? number_format(100 * $covered / $total, 1, ',', '') . ' %' : '0 %';
}

/**
 * Markdown table of the report, for the console and the CI job summary.
 *
 * @param array<string, array{covered: int, total: int, loaded: bool}> $stats
 */
function coverageMarkdown(array $stats): string
{
    $rows = "| Fichier | Lignes couvertes | Couverture |\n| --- | ---: | ---: |\n";
    $covered = 0;
    $total = 0;
    foreach ($stats as $label => $s) {
        if (!$s['loaded']) {
            $rows .= "| `$label` | non chargé par les tests | 0 % |\n";
            continue;
        }
        $covered += $s['covered'];
        $total += $s['total'];
        $rows .= "| `$label` | {$s['covered']} / {$s['total']} | " . coveragePercent($s['covered'], $s['total']) . " |\n";
    }
    return $rows . "| **Fichiers chargés** | **$covered / $total** | **" . coveragePercent($covered, $total) . "** |\n";
}
