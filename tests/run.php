<?php

// Tests unitaires de vhosts.php, sans dépendance : php tests/run.php (code de sortie 1 en cas d'échec).
// Ils tournent sous Windows (XAMPP) comme dans la CI Linux : rien n'y dépend d'Apache ni du vrai htdocs.

require __DIR__ . '/coverage.php';
// Coverage (MAN-16): started before vhosts.php is loaded, only when PCOV is there (CI).
if (extension_loaded('pcov')) {
    \pcov\start();
}
require __DIR__ . '/../vhosts.php';

// Compteurs en propriétés statiques : PHPStan ne suit pas les variables globales modifiées dans check().
final class Results
{
    public static int $total = 0;
    public static int $failures = 0;
}

function check(string $label, bool $ok): void
{
    Results::$total++;
    if (!$ok) {
        Results::$failures++;
        echo "ECHEC $label\n";
    }
}

function section(string $name): void
{
    echo "== $name\n";
}

section('renderConf : vhosts générés');
$vhosts = [
    'dossier' => ['host' => 'dossier.localhost', 'root' => ''],
    'proxy' => ['host' => 'proxy.localhost', 'root' => '', 'port' => 18080],
    'lien' => ['host' => 'lien.localhost', 'root' => '', 'url' => 'https://lien.localhost:8443/'],
];
foreach (['liste vide' => [], 'trois vhosts' => $vhosts] as $case => $list) {
    $conf = renderConf($list);
    preg_match_all('#<VirtualHost ([^>]+)>(.*?)</VirtualHost>#s', $conf, $blocks, PREG_SET_ORDER);
    preg_match_all('/ServerName (\S+)/', $conf, $names);
    check("$case : localhost est le premier vhost (MAN-5)", ($names[1][0] ?? '') === 'localhost');
    check("$case : manager.localhost est déclaré (MAN-2)", in_array(MANAGER_HOST, $names[1], true));
    check(
        "$case : manager.localhost ne sert que le dossier manager",
        (bool) preg_match('#ServerName manager\.localhost\s+DocumentRoot "[^"]+/manager"#', $conf),
    );
    check("$case : nombre de vhosts", count($blocks) === 2 + count($list));
    foreach ($blocks as [, $address, $body]) {
        check("$case : vhost en *:80", $address === '*:80');
        check(
            "$case : Require local avec AuthMerging And (MAN-1)",
            (bool) preg_match('#<Location "/">\s+AuthMerging And\s+Require local\s+</Location>#', $body),
        );
    }
    check(
        "$case : le hash et la version sont exposés",
        str_contains($conf, 'SetEnv MANAGER_VHOSTS ' . configHash($list))
        && str_contains($conf, 'SetEnv MANAGER_CONF_VERSION ' . CONF_VERSION),
    );
    check("$case : aucun Require all granted", !str_contains($conf, 'Require all granted'));
}
$proxyHost = 'proxy.localhost';
$conf = renderConf($vhosts);
check(
    'proxy : 127.0.0.1 puis [::1] en secours, WebSockets compris (MAN-13)',
    str_contains($conf, "BalancerMember http://127.0.0.1:18080 upgrade=websocket\n")
    && str_contains($conf, "BalancerMember http://[::1]:18080 upgrade=websocket status=+H\n")
    && str_contains($conf, "ProxyPass / balancer://$proxyHost/\n")
    && str_contains($conf, "ProxyPassReverse / balancer://$proxyHost/\n"),
);
check(
    'proxy : modules du balancer chargés (MAN-13)',
    str_contains($conf, "<IfModule !mod_proxy_balancer.c>\n    LoadModule proxy_balancer_module modules/mod_proxy_balancer.so\n</IfModule>")
    && str_contains($conf, 'LoadModule slotmem_shm_module') && str_contains($conf, 'LoadModule lbmethod_byrequests_module'),
);
check('sans vhost à port, aucun module chargé (MAN-13)', !str_contains(renderConf([]), 'LoadModule'));
check('plus de proxy vers « localhost » (MAN-13)', !str_contains($conf, 'http://localhost:'));
check('lien direct redirigé', str_contains(renderConf($vhosts), 'Redirect 302 / "https://lien.localhost:8443/"'));
check('le hash dépend de la liste', configHash([]) !== configHash($vhosts));

section('validateVhosts : formulaire');
$errorFor = function (array $entry): ?string {
    [, $errors] = validateVhosts(['p' => $entry], ['p']);
    return $errors['p'] ?? null;
};
check('domaine valide accepté', $errorFor(['host' => 'p.localhost']) === null);
check('domaine vide : pas de vhost', validateVhosts(['p' => ['host' => '']], ['p']) === [[], []]);
check('domaine invalide refusé', $errorFor(['host' => 'pas un domaine']) !== null);
check('localhost réservé', $errorFor(['host' => 'localhost']) !== null);
check('manager.localhost réservé', $errorFor(['host' => MANAGER_HOST]) !== null);
check('dossier avec .. refusé', $errorFor(['host' => 'p.localhost', 'root' => '../../etc']) !== null);
check('dossier inexistant refusé', $errorFor(['host' => 'p.localhost', 'root' => 'absent-' . uniqid()]) !== null);
check('port hors plage refusé', $errorFor(['host' => 'p.localhost', 'port' => '80']) !== null);
check('port valide accepté', $errorFor(['host' => 'p.localhost', 'port' => '18080']) === null);
check('lien javascript: refusé', $errorFor(['host' => 'p.localhost', 'url' => 'javascript:alert(1)']) !== null);
check('lien et port ensemble refusés', $errorFor(['host' => 'p.localhost', 'url' => 'https://p.localhost/', 'port' => '18080']) !== null);
[, $dup] = validateVhosts(['a' => ['host' => 'x.localhost'], 'b' => ['host' => 'x.localhost']], ['a', 'b']);
check('domaine en double refusé', isset($dup['b']));

section('sanitizeVhosts et vhostUrl : vhosts.json relu (MAN-4)');
$clean = sanitizeVhosts([
    'ok' => ['host' => 'ok.localhost', 'root' => ''],
    'inconnu' => ['host' => 'inconnu.localhost', 'root' => ''],
    '../../evasion' => ['host' => 'evasion.localhost', 'root' => ''],
    'mauvais' => ['host' => 'pas un domaine', 'root' => ''],
    'js' => ['host' => 'js.localhost', 'root' => '', 'url' => 'javascript:alert(1)'],
    'texte' => 'pas un tableau',
], ['ok', 'mauvais', 'js', 'texte']);
check('seule l\'entrée valide est gardée', array_keys($clean) === ['ok']);
check('lien javascript: ignoré', vhostUrl(['host' => 'x.localhost', 'url' => 'javascript:alert(1)']) === 'http://x.localhost/');
check('lien https gardé', vhostUrl(['host' => 'x.localhost', 'url' => 'https://x.localhost:8443/']) === 'https://x.localhost:8443/');
check('sans lien : http://domaine/', vhostUrl(['host' => 'x.localhost']) === 'http://x.localhost/');

section('suggestedHost et needsHostsEntry (MAN-8)');
foreach (['日本語' => 'projet.localhost', '---' => 'projet.localhost', 'été' => 'ete.localhost',
    'Café Crème' => 'cafe-creme.localhost', 'Mon Projet 2' => 'mon-projet-2.localhost'] as $name => $expected) {
    check("suggestedHost(« $name »)", suggestedHost($name) === $expected && preg_match(HOST_PATTERN, $expected));
}
$hosts = "127.0.0.1 a.test#note\n127.0.0.1  b.test # note\n::1 c.test\n127.0.0.1 x.test d.test\n#127.0.0.1 e.test\n127.0.0.1 f.test.exemple\n";
check('# collé au nom reconnu', !needsHostsEntry('a.test', $hosts));
check('commentaire après un espace reconnu', !needsHostsEntry('b.test', $hosts));
check('ligne ::1 reconnue', !needsHostsEntry('c.test', $hosts));
check('second nom de la ligne reconnu', !needsHostsEntry('d.test', $hosts));
check('ligne commentée ignorée', needsHostsEntry('e.test', $hosts));
check('préfixe d\'un autre nom ignoré', needsHostsEntry('f.test', $hosts));
check('*.localhost sans fichier hosts', !needsHostsEntry('x.localhost', ''));

section('isIncludeActive, writeFileAtomic, restoreFile (MAN-6)');
$line = 'IncludeOptional "conf/extra/httpd-manager-vhosts.conf"';
check('include actif', isIncludeActive("# x\n$line\n"));
check('include actif en CRLF', isIncludeActive("# x\r\n$line\r\n"));
check('include indenté', isIncludeActive("  $line\n"));
check('include commenté ignoré', !isIncludeActive("#$line\n") && !isIncludeActive("# $line\n"));
$dir = sys_get_temp_dir() . '/manager-tests-' . uniqid();
mkdir($dir);
$file = "$dir/cible.txt";
check('écriture atomique', writeFileAtomic($file, 'v1') && file_get_contents($file) === 'v1');
check('remplacement atomique', writeFileAtomic($file, 'v2') && file_get_contents($file) === 'v2');
check('aucun fichier temporaire restant', glob("$dir/mgr*") === []);
restoreFile($file, 'avant');
check('restauration du contenu', file_get_contents($file) === 'avant');
restoreFile($file, null);
check('restauration d\'un fichier absent : supprimé', !file_exists($file));
// Échec d'écriture : fichier en lecture seule sous Windows, dossier en lecture seule ailleurs.
// php_uname() plutôt que PHP_OS_FAMILY : PHPStan connaît la constante et jugerait la condition figée.
$windows = stripos(php_uname('s'), 'Windows') === 0;
file_put_contents($file, 'intact');
$windows ? chmod($file, 0444) : chmod($dir, 0555);
check('échec d\'écriture signalé', !writeFileAtomic($file, 'nouveau'));
check('échec : contenu intact', file_get_contents($file) === 'intact');
$windows ? chmod($file, 0644) : chmod($dir, 0755);
check('échec : aucun fichier temporaire restant', glob("$dir/mgr*") === []);
@unlink($file);
@rmdir($dir);

section('Contrôles d\'accès (MAN-2, MAN-3)');
$request = function (array $server): void {
    foreach (['REMOTE_ADDR', 'HTTP_HOST', 'HTTP_ORIGIN', 'HTTP_SEC_FETCH_SITE'] as $key) {
        unset($_SERVER[$key]);
    }
    $_SERVER = $server + $_SERVER;
};
$request(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:80']);
check('client local, Host localhost', isLocalClient() && isLocalhostName(requestHost()));
$request(['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'localhost']);
check('client du réseau refusé', !isLocalClient());
$request(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'evil.example']);
check('Host étranger (DNS rebinding) refusé', !isLocalhostName(requestHost()));
$request(['HTTP_HOST' => 'manager.localhost', 'HTTP_ORIGIN' => 'http://manager.localhost', 'HTTP_SEC_FETCH_SITE' => 'same-origin']);
check('envoi de la même origine accepté', isSameOriginRequest());
$request(['HTTP_HOST' => 'manager.localhost', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_SEC_FETCH_SITE' => 'same-site']);
check('envoi depuis localhost (un lab) refusé', !isSameOriginRequest());
$request(['HTTP_HOST' => 'localhost', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);
check('envoi depuis un autre site refusé', !isSameOriginRequest());
$request(['HTTP_HOST' => 'localhost']);
check('sans en-têtes (curl local) accepté', isSameOriginRequest());

section('Couverture : calcul et rapport (MAN-16)');
$stats = coverageByFile(
    ['/p/a.php' => [3 => 1, 4 => -1, 5 => 2, 6 => -2, 7 => 0]],
    ['a.php' => '/p/a.php', 'b.php' => '/p/b.php'],
);
check('lignes couvertes et exécutables, code mort exclu', $stats['a.php'] === ['covered' => 2, 'total' => 4, 'loaded' => true]);
check('fichier jamais chargé signalé', $stats['b.php'] === ['covered' => 0, 'total' => 0, 'loaded' => false]);
$report = coverageMarkdown($stats);
check('rapport : pourcentage par fichier', str_contains($report, "| `a.php` | 2 / 4 | 50,0 % |"));
check('rapport : fichier non chargé à 0 %', str_contains($report, "| `b.php` | non chargé par les tests | 0 % |"));
check('rapport : total des fichiers chargés', str_contains($report, "| **Fichiers chargés** | **2 / 4** | **50,0 %** |"));
check('fichiers mesurés : pages et vhosts.php, pas les tests', array_keys(projectPhpFiles(dirname(__DIR__))) === ['config.php', 'index.php', 'vhosts.php']);

if (extension_loaded('pcov')) {
    \pcov\stop();
    $report = coverageMarkdown(coverageByFile(\pcov\collect(\pcov\all), projectPhpFiles(dirname(__DIR__))));
    echo "\n== Couverture\n$report";
    $summary = getenv('GITHUB_STEP_SUMMARY');
    if (is_string($summary) && $summary !== '') {
        file_put_contents($summary, "## Couverture des tests\n\n$report", FILE_APPEND);
    }
}

echo Results::$failures
    ? "\n" . Results::$failures . ' échec(s) sur ' . Results::$total . " vérifications.\n"
    : "\n" . Results::$total . " vérifications OK.\n";
exit(Results::$failures ? 1 : 0);
