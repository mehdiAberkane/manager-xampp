<?php

// Helpers of tests/run.php for the scan and the pages: temporary folders, and index.php / config.php run as a
// request in a separate PHP process (see tests/page-prepend.php). Nothing here touches the real htdocs.

// Coverage of the page runs, merged by tests/run.php with its own (MAN-17).
final class PageRuns
{
    /** @var list<array<string, array<int, int>>> */
    public static array $coverage = [];
}

function makeTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);
    return realpath($dir) ?: $dir;
}

/** @param array<string, string> $files relative path => content */
function writeTree(string $root, array $files): void
{
    foreach ($files as $path => $content) {
        $full = "$root/$path";
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0777, true);
        }
        file_put_contents($full, $content);
    }
}

function removeTree(string $dir): void
{
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = "$dir/$entry";
        is_dir($path) && !is_link($path) ? removeTree($path) : @unlink($path);
    }
    @rmdir($dir);
}

/**
 * Runs a page of the manager as one request. $tmp holds the fake htdocs (in $tmp/htdocs) and receives
 * vhosts.json, the Apache conf, the cache and the session; the session's CSRF token is $csrf.
 *
 * @param array<string, string> $server
 * @param array<mixed> $post
 * @return array{status: int, body: string}
 */
function runPage(string $tmp, string $page, array $server, array $post = [], string $csrf = 'jeton-de-test'): array
{
    $result = "$tmp/result.json";
    @unlink($result);
    $env = getenv();
    $env['MANAGER_TEST_REQUEST'] = (string) json_encode(
        ['tmp' => $tmp, 'csrf' => $csrf, 'result' => $result, 'server' => $server, 'post' => $post],
    );
    // The cache of index.php goes to the temporary folder, not to the real one.
    $env['TMP'] = $env['TEMP'] = $env['TMPDIR'] = $tmp;
    $root = dirname(__DIR__);
    $command = [PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/page-prepend.php', '-d', "sys_temp_dir=$tmp", "$root/$page"];
    $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    if (!is_resource($proc)) {
        return ['status' => 0, 'body' => ''];
    }
    $body = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    if ($errors !== '') {
        echo "  stderr de $page : " . trim($errors) . "\n";
    }

    $data = json_decode((string) @file_get_contents($result), true);
    if (!is_array($data)) {
        return ['status' => 0, 'body' => $body];
    }
    if (is_array($data['coverage'] ?? null)) {
        PageRuns::$coverage[] = $data['coverage'];
    }
    // No status set by the page: the default one, 200.
    return ['status' => is_int($data['status']) ? $data['status'] : 200, 'body' => $body];
}
