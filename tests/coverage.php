<?php

// Test coverage (MAN-16), without dependency: measured by the PCOV extension when it is loaded,
// as in CI (setup-php "coverage: pcov"). Locally, without PCOV, tests/run.php skips it.

// Thresholds that fail the CI Tests job (MAN-18): on the total of the measured files, and on each file, so that
// a barely tested file is not hidden by the average. A project file the tests never load fails too.
const COVERAGE_MIN_TOTAL = 85.0;
const COVERAGE_MIN_FILE = 80.0;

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
    return $rows . "| **Fichiers chargés** | **$covered / $total** | **" . coveragePercent($covered, $total) . "** |\n"
        . "\nSeuils : " . coveragePercent((int) COVERAGE_MIN_TOTAL, 100) . ' au total, '
        . coveragePercent((int) COVERAGE_MIN_FILE, 100) . " par fichier (MAN-18).\n";
}

/**
 * Reasons why the coverage is not enough, empty when it meets the thresholds.
 *
 * @param array<string, array{covered: int, total: int, loaded: bool}> $stats
 * @return list<string>
 */
function coverageFailures(array $stats, float $minTotal, float $minFile): array
{
    $failures = [];
    $covered = 0;
    $total = 0;
    foreach ($stats as $label => $s) {
        if (!$s['loaded']) {
            $failures[] = "$label n'est chargé par aucun test";
            continue;
        }
        $covered += $s['covered'];
        $total += $s['total'];
        if ($s['total'] > 0 && 100 * $s['covered'] / $s['total'] < $minFile) {
            $failures[] = "$label : " . coveragePercent($s['covered'], $s['total']) . ', sous le plancher de '
                . coveragePercent((int) $minFile, 100) . ' par fichier';
        }
    }
    if ($total > 0 && 100 * $covered / $total < $minTotal) {
        $failures[] = 'total : ' . coveragePercent($covered, $total) . ', sous le seuil de ' . coveragePercent((int) $minTotal, 100);
    }
    return $failures;
}
