<?php

// Project scan for the list page (index.php): main technology, last change, stack versions.
// Kept apart from the page so that tests/run.php can test it.

const MAX_FILES = 4000;
const IGNORED_DIRS = ['node_modules', 'vendor', '.git', '.svn', '.idea', '.vscode', 'dist', 'build',
    'target', '__pycache__', 'venv', '.venv', '.next', '.angular', 'bower_components', 'coverage'];

const EXT_TECH = [
    'php' => 'PHP', 'js' => 'JavaScript', 'mjs' => 'JavaScript', 'jsx' => 'React', 'ts' => 'TypeScript',
    'tsx' => 'React', 'vue' => 'Vue.js', 'py' => 'Python', 'java' => 'Java', 'kt' => 'Kotlin',
    'html' => 'HTML/CSS', 'htm' => 'HTML/CSS', 'css' => 'HTML/CSS', 'scss' => 'HTML/CSS',
    'ps1' => 'PowerShell', 'psm1' => 'PowerShell', 'sh' => 'Shell', 'go' => 'Go', 'rb' => 'Ruby',
    'cs' => 'C#', 'c' => 'C', 'cpp' => 'C++', 'rs' => 'Rust', 'md' => 'Markdown',
];

function scanProject(string $dir): array
{
    // Chemin canonique une fois pour toutes : ceux des sous-dossiers le sont alors aussi (voir les liens plus bas).
    $dir = realpath($dir) ?: $dir;
    $counts = [];
    $latest = (int) @filemtime($dir);
    $seen = 0;
    $stack = [$dir];

    while ($stack && $seen < MAX_FILES) {
        $current = array_pop($stack);
        $entries = @scandir($current);
        if ($entries === false) {
            continue;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $current . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                // Un lien symbolique ou une jonction peut mener hors du projet, voire boucler : on ne le suit pas.
                // Sous Windows, is_link() ne reconnaît pas les jonctions NTFS, mais readlink() renvoie leur cible
                // (et, pour un dossier ordinaire, son propre chemin).
                $target = @readlink($path);
                if (is_link($path) || ($target !== false && strcasecmp($target, $path) !== 0)) {
                    continue;
                }
                if (!in_array(strtolower($entry), IGNORED_DIRS, true)) {
                    $stack[] = $path;
                }
                continue;
            }
            $seen++;
            $latest = max($latest, (int) @filemtime($path));
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (isset(EXT_TECH[$ext])) {
                $tech = EXT_TECH[$ext];
                $counts[$tech] = ($counts[$tech] ?? 0) + 1;
            }
        }
    }

    return [
        'tech' => detectFramework($dir, $counts) ?? dominantTech($counts),
        'mtime' => $latest,
        'files' => $seen,
        'truncated' => $seen >= MAX_FILES,
    ];
}

// Les fichiers marqueurs priment sur le simple comptage d'extensions. Pour un projet mixte, le langage
// serveur passe avant le framework JS : un package.json sert souvent à l'interface ou à l'outillage.
function detectFramework(string $dir, array $counts = []): ?string
{
    if (is_file("$dir/wp-config.php") || is_dir("$dir/wp-content")) {
        return 'WordPress';
    }
    // Application de bureau Tauri : interface web + cœur Rust dans src-tauri/.
    if (is_file("$dir/src-tauri/Cargo.toml") || is_file("$dir/src-tauri/tauri.conf.json")) {
        return 'Tauri';
    }
    if (is_file("$dir/go.mod")) {
        return 'Go';
    }
    if (is_file("$dir/Cargo.toml")) {
        return 'Rust';
    }
    if (is_file("$dir/composer.json")) {
        $composer = (string) file_get_contents("$dir/composer.json");
        if (str_contains($composer, 'laravel/framework')) {
            return 'Laravel';
        }
        return str_contains($composer, 'symfony/') ? 'Symfony' : 'PHP';
    }
    if (is_file("$dir/pom.xml") || is_file("$dir/build.gradle")) {
        return 'Java';
    }
    if (is_file("$dir/requirements.txt") || is_file("$dir/pyproject.toml")) {
        return 'Python';
    }
    if (is_file("$dir/package.json")) {
        return detectJsFramework("$dir/package.json", $counts);
    }
    if (is_file("$dir/manifest.json")
        && str_contains((string) file_get_contents("$dir/manifest.json"), 'manifest_version')) {
        return 'Extension Chrome';
    }
    return null;
}

function detectJsFramework(string $packageJson, array $counts): string
{
    $pkg = json_decode((string) file_get_contents($packageJson), true);
    $pkg = is_array($pkg) ? $pkg : [];
    // Un champ dependencies qui n'est pas un objet (package.json abîmé) ne doit pas faire planter le scan.
    $deps = array_merge(
        is_array($pkg['dependencies'] ?? null) ? $pkg['dependencies'] : [],
        is_array($pkg['devDependencies'] ?? null) ? $pkg['devDependencies'] : [],
    );
    // Les méta-frameworks avant la bibliothèque qu'ils embarquent (next avant react, nuxt avant vue).
    foreach (['@angular/core' => 'Angular', 'electron' => 'Electron', 'next' => 'Next.js', 'nuxt' => 'Nuxt',
        '@nestjs/core' => 'NestJS', 'svelte' => 'Svelte', 'react' => 'React', 'vue' => 'Vue.js',
        'express' => 'Express'] as $dep => $tech) {
        if (isset($deps[$dep])) {
            return $tech;
        }
    }
    // Sans framework connu, le package.json n'est peut-être que de l'outillage : si les fichiers du projet sont
    // nettement (au moins deux fois plus) d'un autre langage que le JavaScript, c'est lui qui l'emporte.
    $jsFamily = ['JavaScript', 'TypeScript', 'React', 'Vue.js'];
    $jsFiles = array_sum(array_intersect_key($counts, array_flip($jsFamily)));
    $dominant = dominantTech($counts);
    if (!in_array($dominant, [...$jsFamily, 'Markdown', 'Inconnu'], true) && $counts[$dominant] >= 2 * max(1, $jsFiles)) {
        return $dominant;
    }
    return isset($deps['typescript']) ? 'TypeScript' : 'Node.js';
}

function dominantTech(array $counts): string
{
    if (!$counts) {
        return 'Inconnu';
    }
    // Le Markdown ne compte que s'il n'y a rien d'autre.
    if (count($counts) > 1) {
        unset($counts['Markdown']);
    }
    arsort($counts);
    return array_key_first($counts);
}

// Lance un programme avec ses arguments en liste : pas de cmd.exe ni de ligne de commande à échapper.
function commandOutput(array $command): string
{
    // ['redirect', 1] (stderr vers stdout) est valide depuis PHP 7.4 mais absent des définitions de PHPStan.
    // @phpstan-ignore argument.type
    $proc = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($proc)) {
        return '';
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    return $output;
}

/** @return array<string, mixed> scanProject() with the name of the project and the time it took */
function scanNamed(string $name): array
{
    $start = hrtime(true);
    $scan = scanProject(ROOT . '/' . $name);
    return ['name' => $name] + $scan + ['ms' => (int) round((hrtime(true) - $start) / 1e6)];
}

/**
 * @param list<string> $names
 * @return array<string, mixed> the content of the cache
 */
function scanAll(array $names): array
{
    $start = hrtime(true);
    $projects = array_map(scanNamed(...), $names);
    return ['at' => time(), 'ms' => (int) round((hrtime(true) - $start) / 1e6), 'projects' => $projects, 'versions' => stackVersions()];
}

/** @return array<string, mixed>|null null: no usable cache (absent, truncated, older format, edited by hand) */
function readCache(string $file): ?array
{
    $cache = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    return isValidCache($cache) ? $cache : null;
}

/** @param array<string, mixed> $cache */
function writeCache(string $file, array $cache): bool
{
    $json = json_encode($cache);
    return $json !== false && writeFileAtomic($file, $json);
}

/**
 * Runs $work while holding the scan lock, so that only one scan runs at a time. The lock goes away with the process,
 * even if it crashes. If the lock file cannot be opened, the work is done anyway.
 *
 * @template T
 * @param callable(): T $work
 * @return T|null null: the lock is held by another request and $wait is false
 */
function withScanLock(string $cacheFile, bool $wait, callable $work): mixed
{
    $lock = @fopen("$cacheFile.lock", 'c');
    if ($lock !== false && !flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return null;
    }
    try {
        return $work();
    } finally {
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/**
 * Full scan, written to the cache. Skipped when a scan has just ended ($cooldown seconds), including the one
 * waited for.
 *
 * @param list<string> $names
 * @return array{cache: array<string, mixed>, written: bool}|null null: another scan is running and $wait is false
 */
function refreshScan(string $cacheFile, array $names, int $cooldown, bool $wait): ?array
{
    return withScanLock($cacheFile, $wait, function () use ($cacheFile, $names, $cooldown): array {
        $cache = readCache($cacheFile);
        if ($cache !== null && time() - $cache['at'] < $cooldown) {
            return ['cache' => $cache, 'written' => true];
        }
        $cache = scanAll($names);
        return ['cache' => $cache, 'written' => writeCache($cacheFile, $cache)];
    });
}

/**
 * Keeps the cached projects in step with the folders of htdocs: the removed ones go, the new ones are scanned.
 *
 * @param list<array<string, mixed>> $projects
 * @param list<string> $names
 * @return list<array<string, mixed>>
 */
function syncProjects(array $projects, array $names): array
{
    $known = array_column($projects, null, 'name');
    return array_map(fn(string $name): array => $known[$name] ?? scanNamed($name), $names);
}

// « à 13:00 », ou « le 30/12 à 13:00 » si l'analyse n'est pas d'aujourd'hui.
function scanLabel(int $at, int $ms, ?int $now = null): string
{
    $day = date('Y-m-d', $at) === date('Y-m-d', $now ?? time()) ? '' : 'le ' . date('d/m', $at) . ' ';
    return $day . 'à ' . date('H:i', $at) . ' en ' . number_format($ms / 1000, 1, ',', '') . ' s';
}

function stackVersions(): array
{
    $xamppDir = dirname(__DIR__, 2);
    $ini = @parse_ini_file("$xamppDir/properties.ini", true) ?: [];
    $xampp = preg_replace('/-\d+$/', '', $ini['General']['base_stack_version'] ?? '') ?: '?';

    // mysqld --version : "...mysqld.exe  Ver 10.4.32-MariaDB for Win64..."
    $db = ['MySQL', '?'];
    $mysqld = realpath("$xamppDir/mysql/bin/mysqld.exe");
    $out = $mysqld !== false ? commandOutput([$mysqld, '--version']) : '';
    if (preg_match('/Ver\s+([\d.]+)(-MariaDB)?/i', $out, $m)) {
        $db = [!empty($m[2]) ? 'MariaDB' : 'MySQL', $m[1]];
    }

    return ['XAMPP' => $xampp, 'PHP' => PHP_VERSION, $db[0] => $db[1]];
}

// Le cache est relu tel quel par la page : sa structure est vérifiée avant usage.
function isValidCache(mixed $cache): bool
{
    if (!is_array($cache) || !is_int($cache['at'] ?? null) || !is_int($cache['ms'] ?? null)
        || !is_array($cache['projects'] ?? null) || !is_array($cache['versions'] ?? null)) {
        return false;
    }
    // Une date dans le futur (horloge reculée) figerait la page et « rafraîchir » jusqu'à cette date.
    // Une version qui n'est pas une chaîne ferait planter l'affichage.
    if ($cache['at'] > time() || $cache['versions'] !== array_filter($cache['versions'], 'is_string')) {
        return false;
    }
    foreach ($cache['projects'] as $p) {
        if (!is_array($p) || !is_string($p['name'] ?? null) || !is_string($p['tech'] ?? null)
            || !is_int($p['mtime'] ?? null) || !is_int($p['files'] ?? null) || !is_bool($p['truncated'] ?? null)
            || !is_int($p['ms'] ?? null)) {
            return false;
        }
    }
    return true;
}

function relativeDate(int $ts): string
{
    $days = (int) floor((time() - $ts) / 86400);
    return match (true) {
        $days < 1 => "aujourd'hui",
        $days === 1 => 'hier',
        $days < 30 => "il y a $days jours",
        $days < 365 => 'il y a ' . floor($days / 30) . ' mois',
        default => 'il y a ' . floor($days / 365) . ' an' . ($days >= 730 ? 's' : ''),
    };
}
