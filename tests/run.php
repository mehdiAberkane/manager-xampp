<?php

// Tests unitaires de vhosts.php, sans dépendance : php tests/run.php (code de sortie 1 en cas d'échec).
// Ils tournent sous Windows (XAMPP) comme dans la CI Linux : rien n'y dépend d'Apache ni du vrai htdocs.

require __DIR__ . '/coverage.php';
// Coverage (MAN-16): started before vhosts.php is loaded, only when PCOV is there (CI).
if (extension_loaded('pcov')) {
    \pcov\start();
}
require __DIR__ . '/pages.php';
// Every path the functions read or write points to a temporary folder: the real vhosts.json and the real Apache conf
// can never be touched, even by the tests that save.
$stateDir = makeTempDir('manager-state');
define('ROOT', "$stateDir/htdocs");
define('VHOSTS_FILE', "$stateDir/vhosts.json");
define('VHOSTS_CONF', "$stateDir/httpd-manager-vhosts.conf");
define('VHOSTS_INCLUDE_IN', "$stateDir/httpd-vhosts.conf");
writeTree($stateDir, ['htdocs/ok/index.php' => '', 'htdocs/spa/dist/index.html' => '', 'htdocs/autre/index.php' => '', 'httpd-vhosts.conf' => "# main\n"]);
require __DIR__ . '/../vhosts.php';
require __DIR__ . '/../scan.php';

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
    check(
        "$case : /server-info et /server-status fermés au niveau serveur, avant les vhosts (MAN-21)",
        (bool) preg_match('#<LocationMatch "\^/server-\(status\|info\)">\s+Require all denied\s+</LocationMatch>.*<VirtualHost#s', $conf)
        && strpos($conf, '<LocationMatch') < strpos($conf, '<VirtualHost'),
    );
    check("$case : seul manager.localhost pose MANAGER_ORIGIN (MAN-22)", substr_count($conf, 'SetEnv MANAGER_ORIGIN 1') === 1
        && (bool) preg_match('/ServerName manager\.localhost(?:(?!<\/VirtualHost>).)*SetEnv MANAGER_ORIGIN 1/s', $conf));
    check(
        "$case : manager.localhost refuse tout sauf les fichiers du manager (MAN-24)",
        (bool) preg_match('#ServerName manager\.localhost(?:(?!</VirtualHost>).)*<LocationMatch "([^"]+)">\s+Require all denied#s', $conf, $m),
    );
    foreach (['/' => false, '/config.php' => false, '/index.php' => false, '/style.css' => false, '/favicon.svg' => false,
        '/phpmyadmin/index.php' => true, '/server-info' => true, '/cgi-bin/x' => true, '/vhosts.json' => true, '/config.php/x' => true] as $path => $denied) {
        check("$case : manager.localhost$path " . ($denied ? 'refusé' : 'servi') . ' (MAN-24)', preg_match('#' . ($m[1] ?? '^$') . '#', $path) === (int) $denied);
    }
    check(
        "$case : le vhost par défaut refuse les noms étrangers (MAN-20)",
        (bool) preg_match('/^(.*?)<\/VirtualHost>/s', $conf, $first)
        && (bool) preg_match('/<If "%\{HTTP_HOST\} !~ m#([^#]+)#i">\s+Require all denied\s+<\/If>/', $first[1], $m),
    );
    foreach (['localhost' => true, 'LOCALHOST:80' => true, '127.0.0.1' => true, '[::1]:80' => true, '' => true, 'evil.example' => false,
        'attacker.test:80' => false, 'localhost.evil.example' => false, '127.0.0.1.evil.example' => false, 'host.docker.internal' => false] as $name => $served) {
        check("$case : Host « $name » " . ($served ? 'servi' : 'refusé') . ' (MAN-20)', preg_match('#' . ($m[1] ?? '^$') . '#i', $name) === (int) $served);
    }
    check("$case : aucun Require all granted", !str_contains($conf, 'Require all granted'));
}
// Same list in .htaccess, which also covers http://localhost/manager/.
preg_match('/<FilesMatch "([^"]+)">\s+Require all denied/', (string) file_get_contents(__DIR__ . '/../.htaccess'), $m);
foreach (['index.php' => false, 'config.php' => false, 'style.css' => false, 'favicon.svg' => false, '' => false, 'manager' => false,
    'vhosts.json' => true, 'vhosts.json.bak' => true, 'mgr1.tmp' => true, 'vhosts.php' => true, 'scan.php' => true, 'README.md' => true, '.gitignore' => true] as $name => $denied) {
    check(".htaccess : « $name » " . ($denied ? 'refusé' : 'servi') . ' (MAN-24)', preg_match('#' . ($m[1] ?? '^$') . '#', $name) === (int) $denied);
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
check('lien avec ${…} refusé : Apache y mettrait une variable (MAN-25)', $errorFor(['host' => 'p.localhost', 'url' => 'https://p.localhost/${PATH}']) !== null);
check('lien avec un octet nul refusé (MAN-25)', $errorFor(['host' => 'p.localhost', 'url' => "https://p.localhost/a\x00b"]) !== null);
check('lien avec requête et ancre accepté', $errorFor(['host' => 'p.localhost', 'url' => 'https://p.localhost:8443/a%20b?x=1&y=2#z']) === null);
check('sous-domaine de manager.localhost refusé (MAN-25)', $errorFor(['host' => 'x.' . MANAGER_HOST]) !== null);
[, $errors] = validateVhosts(['a${PATH}' => ['host' => 'a.localhost']], ['a${PATH}']);
check('dossier dont le nom contient ${ refusé (MAN-25)', isset($errors['a${PATH}']));
[, $dup] = validateVhosts(['a' => ['host' => 'x.localhost'], 'b' => ['host' => 'x.localhost']], ['a', 'b']);
check('domaine en double refusé', isset($dup['b']));

section('sanitizeVhosts et vhostUrl : vhosts.json relu (MAN-4)');
$read = inspectVhosts([
    'ok' => ['host' => 'ok.localhost', 'root' => ''],
    'inconnu' => ['host' => 'inconnu.localhost', 'root' => ''],
    '../../evasion' => ['host' => 'evasion.localhost', 'root' => ''],
    'mauvais' => ['host' => 'pas un domaine', 'root' => ''],
    'js' => ['host' => 'js.localhost', 'root' => '', 'url' => 'javascript:alert(1)'],
    'texte' => 'pas un tableau',
], ['ok', 'mauvais', 'js', 'texte']);
check('seule l\'entrée valide est gardée', array_keys($read['vhosts']) === ['ok']);
check('les autres sont écartées avec leur raison (MAN-29)', array_keys($read['rejected']) === ['inconnu', '../../evasion', 'mauvais', 'js', 'texte']
    && !in_array('', array_column($read['rejected'], 'reason'), true));
check('projet absent distingué d\'une entrée à corriger (MAN-29)', !$read['rejected']['inconnu']['exists'] && $read['rejected']['mauvais']['exists']);
$nested = inspectVhosts(['ok' => ['host' => ['x'], 'root' => '']], ['ok']);
check('valeur imbriquée sans avertissement PHP (MAN-29)', $nested['vhosts'] === []);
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

section('vhosts.json, conf et Apache d\'accord ou non (MAN-29)');
$accept = fn(): array => [true, 'Syntax OK'];
$state = function (string $loaded): string {
    $_SERVER['MANAGER_VHOSTS'] = $loaded;
    return vhostsState(loadVhosts());
};
check('installation neuve : rien à faire', $state('') === 'ok');
$two = ['ok' => ['host' => 'ok.localhost', 'root' => ''], 'spa' => ['host' => 'spa.localhost', 'root' => 'dist']];
check('enregistrement accepté', saveVhosts($two, $accept) === null && loadVhosts() === $two);
check('conf à jour, Apache en retard : redémarrer', $state('ancien') === 'restart');
check('tout est d\'accord : rien à faire, rien d\'écarté', $state(configHash($two)) === 'ok' && readVhosts()['rejected'] === []);
check('aucune copie de secours dans le cas normal', glob(VHOSTS_FILE . '.*') === []);
rename("$stateDir/htdocs/spa/dist", "$stateDir/htdocs/spa/ailleurs");
$read = readVhosts();
check('dossier web disparu : entrée écartée avec sa raison', array_keys($read['vhosts']) === ['ok'] && str_contains($read['rejected']['spa']['reason'], '« dist »')
    && $read['rejected']['spa']['entry'] === $two['spa']);
check('dossier web disparu : « enregistrez », pas « redémarrez »', $state(configHash($two)) === 'save');
$error = saveVhosts(['ok' => $two['ok']], $accept);
$copies = glob(VHOSTS_FILE . '.*.bak') ?: [];
check('enregistrer sans lui garde une copie', $error === null && count($copies) === 1
    && json_decode((string) file_get_contents($copies[0]), true) === $two);
array_map('unlink', $copies);
file_put_contents(VHOSTS_FILE, '{"ok": {');
check('vhosts.json illisible : signalé', readVhosts()['unreadable'] && $state(configHash($two)) === 'save');
saveVhosts([], $accept);
$copies = glob(VHOSTS_FILE . '.*.bak') ?: [];
check('vhosts.json illisible : copie gardée avant de l\'écraser', count($copies) === 1 && file_get_contents($copies[0]) === '{"ok": {' && !readVhosts()['unreadable']);
array_map('unlink', $copies);
unset($_SERVER['MANAGER_VHOSTS']);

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

section('scan.php : techno des projets (MAN-17)');
$scanDir = makeTempDir('manager-scan');
writeTree($scanDir, [
    'wp/wp-config.php' => '<?php',
    'tauri/src-tauri/tauri.conf.json' => '{}',
    'tauri/package.json' => '{"dependencies": {"react": "1"}}',
    'go/go.mod' => 'module demo',
    'rust/Cargo.toml' => '[package]',
    'laravel/composer.json' => '{"require": {"laravel/framework": "11"}}',
    'symfony/composer.json' => '{"require": {"symfony/console": "7"}}',
    'php/composer.json' => '{}',
    'java/pom.xml' => '<project/>',
    'python/requirements.txt' => 'flask',
    'next/package.json' => '{"dependencies": {"next": "15", "react": "19"}}',
    'ts/package.json' => '{"devDependencies": {"typescript": "5"}}',
    'abime/package.json' => '{"dependencies": "pas un objet"}',
    'outillage/package.json' => '{}',
    'outillage/a.py' => '', 'outillage/b.py' => '', 'outillage/c.py' => '', 'outillage/d.js' => '',
    'extension/manifest.json' => '{"manifest_version": 3}',
    'statique/index.html' => '', 'statique/style.css' => '', 'statique/README.md' => '',
    'doc/README.md' => '', 'doc/node_modules/lib/x.js' => '', 'doc/vendor/y.php' => '',
    'vide/.gitkeep' => '',
]);
$expected = [
    'wp' => 'WordPress', 'tauri' => 'Tauri', 'go' => 'Go', 'rust' => 'Rust', 'laravel' => 'Laravel',
    'symfony' => 'Symfony', 'php' => 'PHP', 'java' => 'Java', 'python' => 'Python', 'next' => 'Next.js',
    'ts' => 'TypeScript', 'abime' => 'Node.js', 'outillage' => 'Python', 'extension' => 'Extension Chrome',
    'statique' => 'HTML/CSS', 'doc' => 'Markdown', 'vide' => 'Inconnu',
];
foreach ($expected as $project => $tech) {
    $scan = scanProject("$scanDir/$project");
    check("scanProject($project) : $tech", $scan['tech'] === $tech);
}
$scan = scanProject("$scanDir/doc");
check('scanProject : node_modules et vendor ignorés', $scan['files'] === 1 && $scan['truncated'] === false);
touch("$scanDir/statique/index.html", 1_700_000_000);
touch("$scanDir/statique/style.css", 1_700_000_100);
touch("$scanDir/statique/README.md", 1_600_000_000);
touch("$scanDir/statique", 1_500_000_000);
check('scanProject : date du fichier le plus récent', scanProject("$scanDir/statique")['mtime'] === 1_700_000_100);
check('dominantTech : rien à compter', dominantTech([]) === 'Inconnu');
check('dominantTech : le Markdown passe après le reste', dominantTech(['Markdown' => 9, 'Go' => 1]) === 'Go');
check(
    'detectJsFramework : le JavaScript reste si les autres fichiers ne dominent pas',
    detectJsFramework("$scanDir/outillage/package.json", ['Python' => 3, 'JavaScript' => 2]) === 'Node.js',
);
removeTree($scanDir);

section('scan.php : cache, dates et versions (MAN-17)');
$project = ['name' => 'demo', 'tech' => 'Go', 'mtime' => 1, 'files' => 2, 'truncated' => false, 'ms' => 3];
check('cache valide', isValidCache(['at' => 1, 'ms' => 5, 'projects' => [$project], 'versions' => []]));
check('cache daté du futur refusé (MAN-26)', !isValidCache(['at' => time() + 3600, 'ms' => 5, 'projects' => [$project], 'versions' => []]));
check('cache avec des versions acceptées', isValidCache(['at' => 1, 'ms' => 5, 'projects' => [$project], 'versions' => ['PHP' => '8.2', 'XAMPP' => '?']]));
check('cache avec une version qui n\'est pas une chaîne refusé (MAN-26)', !isValidCache(['at' => 1, 'ms' => 5, 'projects' => [$project], 'versions' => ['PHP' => ['8.2']]]));
check('cache sans durée refusé (MAN-28)', !isValidCache(['at' => 1, 'projects' => [$project], 'versions' => []]));
check('cache illisible refusé', !isValidCache(null) && !isValidCache('texte'));
check('cache sans date refusé', !isValidCache(['projects' => [], 'versions' => []]));
check('cache avec un projet incomplet refusé', !isValidCache(['at' => 1, 'ms' => 5, 'projects' => [['name' => 'demo']], 'versions' => []]));
check('cache avec un mauvais type refusé', !isValidCache(['at' => 1, 'ms' => 5, 'projects' => [['files' => '2'] + $project], 'versions' => []]));
$day = 86400;
foreach ([0 => "aujourd'hui", 1 => 'hier', 5 => 'il y a 5 jours', 65 => 'il y a 2 mois', 400 => 'il y a 1 an', 800 => 'il y a 2 ans'] as $days => $label) {
    check("relativeDate(-$days j) : $label", relativeDate(time() - $days * $day) === $label);
}
$noon = mktime(13, 0, 0, 12, 31, 2026);
check('scanLabel : heure et durée (MAN-28)', scanLabel($noon, 6234, $noon + 60) === 'à 13:00 en 6,2 s');
check('scanLabel : avec le jour si ce n\'est pas aujourd\'hui (MAN-28)', scanLabel($noon - $day, 900, $noon) === 'le 30/12 à 13:00 en 0,9 s');
check('commandOutput : sortie du programme', commandOutput([PHP_BINARY, '-r', 'echo "ok";']) === 'ok');
check('commandOutput : programme introuvable', commandOutput([__DIR__ . '/introuvable.exe']) === '');
$versions = stackVersions();
check('stackVersions : XAMPP, PHP et la base', ($versions['PHP'] ?? '') === PHP_VERSION && isset($versions['XAMPP']) && count($versions) === 3);

section('handleConfigPost : formulaire de config (MAN-17)');
$saved = null;
$save = function (array $vhosts) use (&$saved): null {
    $saved = $vhosts;
    return null;
};
$failingSave = fn(array $vhosts): string => "Apache refuse la configuration";
$sameOrigin = ['HTTP_HOST' => 'manager.localhost', 'HTTP_ORIGIN' => 'http://manager.localhost', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
$valid = ['csrf' => 'jeton', 'vhosts' => ['demo' => ['host' => 'demo.localhost', 'root' => '']]];
$request(['HTTP_HOST' => 'manager.localhost', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_SEC_FETCH_SITE' => 'same-site']);
$result = handleConfigPost($valid, 'jeton', ['demo'], $save);
check('envoi depuis un lab refusé (403)', $result['status'] === 403 && $saved === null);
$request($sameOrigin);
$result = handleConfigPost(['csrf' => 'faux'] + $valid, 'jeton', ['demo'], $save);
check('jeton CSRF faux refusé (400)', $result['status'] === 400 && $saved === null);
$result = handleConfigPost(['vhosts' => $valid['vhosts']], 'jeton', ['demo'], $save);
check('jeton CSRF absent refusé (400)', $result['status'] === 400 && $saved === null);
$result = handleConfigPost(['csrf' => 'jeton', 'vhosts' => ['demo' => ['host' => 'pas valide', 'root' => '']]], 'jeton', ['demo'], $save);
check('domaine invalide : formulaire réaffiché avec l\'erreur', $result['status'] === 200 && isset($result['errors']['demo'])
    && $result['form']['demo']['host'] === 'pas valide' && $saved === null);
$result = handleConfigPost($valid, 'jeton', ['demo'], $save);
check('enregistrement réussi (303)', $result['status'] === 303 && $result['text'] === 'Vhosts enregistrés (1).'
    && $saved === ['demo' => ['host' => 'demo.localhost', 'root' => '']]);
$result = handleConfigPost($valid, 'jeton', ['demo'], $failingSave);
check('refus d\'Apache : message affiché, formulaire gardé', $result['status'] === 200
    && $result['text'] === 'Apache refuse la configuration' && $result['form'] === $valid['vhosts']);

section('Pages index.php et config.php, lancées comme une requête (MAN-17)');
$pageDir = makeTempDir('manager-pages');
writeTree($pageDir, ['htdocs/demo/go.mod' => 'module demo', 'htdocs/site/index.html' => '<p>']);
$local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'];
$page = runPage($pageDir, 'index.php', $local);
check('index.php : liste des projets du htdocs de test', $page['status'] === 200 && str_contains($page['body'], 'demo')
    && str_contains($page['body'], 'site') && str_contains($page['body'], '>Go<'));
check('index.php : cache écrit dans le dossier de test', is_file("$pageDir/htdocs-manager-cache.json"));
check('index.php : client du réseau refusé (403)', runPage($pageDir, 'index.php', ['REMOTE_ADDR' => '192.168.1.20'] + $local)['status'] === 403);
check('index.php : Host étranger refusé (403)', runPage($pageDir, 'index.php', ['HTTP_HOST' => 'evil.example'] + $local)['status'] === 403);
check('index.php : manager.localhost renvoie vers localhost (302)', runPage($pageDir, 'index.php', ['HTTP_HOST' => 'manager.localhost'] + $local)['status'] === 302);
check('index.php : rafraîchir puis revenir en GET (303)', runPage($pageDir, 'index.php', ['REQUEST_METHOD' => 'POST'] + $local, ['refresh' => '1'])['status'] === 303);


// The page never waits for a scan once it has a result to show (MAN-28).
$cacheFile = "$pageDir/htdocs-manager-cache.json";
$readCache = fn(): array => json_decode((string) file_get_contents($cacheFile), true);
check('cache : durée totale et par projet (MAN-28)', is_int($readCache()['ms']) && is_int($readCache()['projects'][0]['ms']));
$age = function (int $seconds) use ($cacheFile, $readCache): string {
    $json = (string) json_encode(['at' => time() - $seconds] + $readCache());
    file_put_contents($cacheFile, $json);
    return $json;
};
$old = $age(3600);
$page = runPage($pageDir, 'index.php', $local);
check('index.php : cache d\'une heure affiché sans rescanner (MAN-28)', $page['status'] === 200
    && str_contains($page['body'], 'data-stale="1"') && file_get_contents($cacheFile) === $old);
mkdir("$pageDir/htdocs/nouveau");
$page = runPage($pageDir, 'index.php', $local);
check('index.php : dossier créé affiché tout de suite (MAN-28)', str_contains($page['body'], 'data-name="nouveau"')
    && in_array('nouveau', array_column($readCache()['projects'], 'name'), true));
rmdir("$pageDir/htdocs/nouveau");
$page = runPage($pageDir, 'index.php', $local);
check('index.php : dossier supprimé retiré tout de suite (MAN-28)', !str_contains($page['body'], 'data-name="nouveau"')
    && str_contains($page['body'], 'data-name="demo"'));
check('index.php : l\'heure de l\'analyse ne change pas pour un seul dossier (MAN-28)', time() - $readCache()['at'] >= 3600);
$refresh = ['REQUEST_METHOD' => 'POST'] + $local;
$old = (string) file_get_contents($cacheFile);
$lock = fopen("$cacheFile.lock", 'c');
flock($lock, LOCK_EX);
check(
    'index.php : pas de second scan pendant qu\'un autre tourne (MAN-28)',
    runPage($pageDir, 'index.php', $refresh, ['refresh' => '1'])['status'] === 303 && file_get_contents($cacheFile) === $old,
);
fclose($lock);
runPage($pageDir, 'index.php', $refresh, ['refresh' => '1']);
check('index.php : « rafraîchir » refait l\'analyse une fois le verrou libre (MAN-28)', time() - $readCache()['at'] < 60);
$old = (string) file_get_contents($cacheFile);
runPage($pageDir, 'index.php', $refresh, ['refresh' => '1']);
check('index.php : pas de nouvelle analyse avant 10 secondes', file_get_contents($cacheFile) === $old);
$age(3600);
runPage($pageDir, 'index.php', ['HTTP_ORIGIN' => 'http://evil.example'] + $refresh, ['refresh' => '1']);
check('index.php : « rafraîchir » venu d\'un autre site ignoré', time() - $readCache()['at'] >= 3600);
$age(-3600);
runPage($pageDir, 'index.php', $refresh, ['refresh' => '1']);
check('index.php : un cache daté du futur n\'empêche pas de rafraîchir (MAN-26)', $readCache()['at'] <= time());
unlink($cacheFile);
mkdir($cacheFile);
$page = runPage($pageDir, 'index.php', $local);
check('index.php : le dit quand le cache ne peut pas être écrit (MAN-28)', $page['status'] === 200 && str_contains($page['body'], 'pas pu être enregistré'));
rmdir($cacheFile);

$manager = ['HTTP_HOST' => 'manager.localhost', 'MANAGER_ORIGIN' => '1'] + $local;
$page = runPage($pageDir, 'config.php', $manager);
check('config.php : formulaire avec les projets du htdocs de test', $page['status'] === 200
    && str_contains($page['body'], 'name="vhosts[demo][host]"') && str_contains($page['body'], 'jeton-de-test'));
check('config.php : client du réseau refusé (403)', runPage($pageDir, 'config.php', ['REMOTE_ADDR' => '192.168.1.20'] + $manager)['status'] === 403);
check('config.php : Host étranger refusé (403)', runPage($pageDir, 'config.php', ['HTTP_HOST' => 'evil.example'] + $local)['status'] === 403);
check(
    'config.php : localhost renvoie vers manager.localhost une fois la conf chargée (302)',
    runPage($pageDir, 'config.php', ['MANAGER_CONF_VERSION' => CONF_VERSION] + $local)['status'] === 302,
);
check('config.php : reste ouverte sur localhost avant le premier redémarrage', runPage($pageDir, 'config.php', $local)['status'] === 200);
check('config.php : HTTPS refusé sur manager.localhost (MAN-22)', runPage($pageDir, 'config.php', ['HTTPS' => 'on'] + $manager)['status'] === 403);
check('config.php : HTTPS refusé sur localhost (MAN-22)', runPage($pageDir, 'config.php', ['HTTPS' => 'on'] + $local)['status'] === 403);
$shared = ['HTTP_HOST' => 'manager.localhost'] + $local;
check('config.php : manager.localhost servi par un autre vhost refusé (MAN-22)', runPage($pageDir, 'config.php', $shared)['status'] === 403);
check(
    'config.php : ouverte sur le vhost manager.localhost d\'une conf plus ancienne (MAN-22)',
    runPage($pageDir, 'config.php', ['MANAGER_VHOSTS' => 'abc'] + $shared)['status'] === 200,
);
check(
    'config.php : fermée sur manager.localhost si c\'est le vhost par défaut qui répond (MAN-22)',
    runPage($pageDir, 'config.php', ['MANAGER_VHOSTS' => 'abc', 'MANAGER_CONF_VERSION' => '6'] + $shared)['status'] === 403,
);
writeTree($pageDir, ['httpd-manager-vhosts.conf' => renderConf([]), 'httpd-vhosts.conf' => VHOSTS_INCLUDE . "\n"]);
$page = runPage($pageDir, 'config.php', $local);
check('config.php : fermée sur localhost une fois la conf enregistrée (MAN-22)', $page['status'] === 403 && str_contains($page['body'], 'redémarrez Apache'));
$page = runPage($pageDir, 'config.php', $shared);
check('config.php : manager.localhost pas encore chargé (MAN-22)', $page['status'] === 403 && str_contains($page['body'], 'redémarrez-le'));
unlink("$pageDir/httpd-manager-vhosts.conf");
$post = ['REQUEST_METHOD' => 'POST'] + $manager;
check(
    'config.php : envoi depuis un lab refusé (403)',
    runPage($pageDir, 'config.php', ['HTTP_ORIGIN' => 'http://localhost'] + $post, ['csrf' => 'jeton-de-test'])['status'] === 403,
);
check('config.php : jeton CSRF faux refusé (400)', runPage($pageDir, 'config.php', $post, ['csrf' => 'faux'])['status'] === 400);
$page = runPage($pageDir, 'config.php', $post, ['csrf' => 'jeton-de-test', 'vhosts' => ['demo' => ['host' => 'pas valide', 'root' => '']]]);
check('config.php : domaine invalide affiché, rien écrit', $page['status'] === 200
    && str_contains($page['body'], 'Nom de domaine invalide') && !is_file("$pageDir/vhosts.json") && !is_file("$pageDir/httpd-manager-vhosts.conf"));
// vhosts.json that no longer passes the rules (MAN-29).
writeTree($pageDir, ['vhosts.json' => (string) json_encode([
    'demo' => ['host' => 'demo.localhost', 'root' => 'dist'], 'parti' => ['host' => 'parti.localhost', 'root' => ''],
])]);
$page = runPage($pageDir, 'config.php', $manager);
check('config.php : ligne gardée avec sa raison (MAN-29)', str_contains($page['body'], 'value="demo.localhost"')
    && str_contains($page['body'], 'Le dossier « dist »') && str_contains($page['body'], 'Vhosts à corriger'));
check('config.php : projet disparu signalé (MAN-29)', str_contains($page['body'], 'parti (parti.localhost)'));
file_put_contents("$pageDir/httpd-manager-vhosts.conf", renderConf(['demo' => ['host' => 'demo.localhost', 'root' => 'dist']]));
$page = runPage($pageDir, 'index.php', $local);
check('index.php : « enregistrez » et pas « redémarrez » (MAN-29)', str_contains($page['body'], 'et enregistrez') && !str_contains($page['body'], 'redémarrez Apache'));
file_put_contents("$pageDir/vhosts.json", '{');
check('config.php : vhosts.json illisible signalé (MAN-29)', str_contains(runPage($pageDir, 'config.php', $manager)['body'], 'est illisible'));
removeTree($pageDir);
removeTree($stateDir);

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
check('seuils : couverture suffisante, aucun échec', coverageFailures(
    ['a.php' => ['covered' => 9, 'total' => 10, 'loaded' => true], 'b.php' => ['covered' => 17, 'total' => 20, 'loaded' => true]],
    85.0,
    80.0,
) === []);
check('seuils : total sous le seuil', coverageFailures(
    ['a.php' => ['covered' => 84, 'total' => 100, 'loaded' => true]],
    85.0,
    80.0,
) === ['total : 84,0 %, sous le seuil de 85,0 %']);
check('seuils : fichier sous le plancher, même si le total passe', coverageFailures(
    ['a.php' => ['covered' => 7, 'total' => 10, 'loaded' => true], 'b.php' => ['covered' => 100, 'total' => 100, 'loaded' => true]],
    85.0,
    80.0,
) === ['a.php : 70,0 %, sous le plancher de 80,0 % par fichier']);
check('seuils : fichier jamais chargé', coverageFailures(
    ['a.php' => ['covered' => 10, 'total' => 10, 'loaded' => true], 'neuf.php' => ['covered' => 0, 'total' => 0, 'loaded' => false]],
    85.0,
    80.0,
) === ["neuf.php n'est chargé par aucun test"]);
check('rapport : seuils affichés', str_contains($report, 'Seuils : 85,0 % au total, 80,0 % par fichier'));
check('fichiers mesurés : pages, scan.php et vhosts.php, pas les tests', array_keys(projectPhpFiles(dirname(__DIR__))) === ['config.php', 'index.php', 'scan.php', 'vhosts.php']);

if (extension_loaded('pcov')) {
    \pcov\stop();
    $coverage = coverageByFile(mergeCoverage(\pcov\collect(\pcov\all), ...PageRuns::$coverage), projectPhpFiles(dirname(__DIR__)));
    $report = coverageMarkdown($coverage);
    $failures = coverageFailures($coverage, COVERAGE_MIN_TOTAL, COVERAGE_MIN_FILE);
    foreach ($failures as $failure) {
        $report .= "\n**Couverture insuffisante** : $failure.\n";
    }
    echo "\n== Couverture\n$report";
    // Below the thresholds, the job fails like a failed check.
    foreach ($failures as $failure) {
        check("couverture : $failure", false);
    }
    $summary = getenv('GITHUB_STEP_SUMMARY');
    if (is_string($summary) && $summary !== '') {
        file_put_contents($summary, "## Couverture des tests\n\n$report", FILE_APPEND);
    }
}

echo Results::$failures
    ? "\n" . Results::$failures . ' échec(s) sur ' . Results::$total . " vérifications.\n"
    : "\n" . Results::$total . " vérifications OK.\n";
exit(Results::$failures ? 1 : 0);
