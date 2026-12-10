<?php

// Turns a CLI run of index.php or config.php into a request, for the page tests of tests/run.php:
//   php -d auto_prepend_file=tests/page-prepend.php index.php
// The request comes as JSON in MANAGER_TEST_REQUEST. Every path the pages read or write points to its temporary
// folder (fake htdocs, vhosts.json, Apache conf, sessions), so the real ones are never touched.
// On exit, the status code (and the PCOV coverage, when the extension is loaded) go to the result file.

$request = json_decode((string) getenv('MANAGER_TEST_REQUEST'), true);
if (!is_array($request)) {
    exit("MANAGER_TEST_REQUEST manquant\n");
}
$tmp = $request['tmp'];

define('ROOT', $tmp . '/htdocs');
define('VHOSTS_FILE', $tmp . '/vhosts.json');
define('VHOSTS_CONF', $tmp . '/httpd-manager-vhosts.conf');
define('VHOSTS_INCLUDE_IN', $tmp . '/httpd-vhosts.conf');

// A session that already holds the CSRF token, so that a test can send a valid form.
ini_set('session.save_path', $tmp);
file_put_contents($tmp . '/sess_pagetest', 'csrf|' . serialize($request['csrf']));
session_id('pagetest');

$_SERVER = $request['server'] + $_SERVER;
$_POST = $request['post'];

if (extension_loaded('pcov')) {
    \pcov\start();
}

register_shutdown_function(function () use ($request): void {
    $coverage = null;
    if (extension_loaded('pcov')) {
        \pcov\stop();
        $coverage = \pcov\collect(\pcov\all);
    }
    file_put_contents($request['result'], json_encode(['status' => http_response_code(), 'coverage' => $coverage]));
});
