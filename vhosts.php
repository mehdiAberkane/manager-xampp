<?php

// Fonctions partagées : liste des projets et gestion des vhosts Apache.

const APACHE_DIR = __DIR__ . '/../../apache';
// The paths the pages read and write can be set beforehand: tests/page-prepend.php points them to a temporary
// folder, so the page tests never scan the real htdocs nor touch the real Apache conf.
defined('ROOT') || define('ROOT', __DIR__ . '/..');
defined('VHOSTS_FILE') || define('VHOSTS_FILE', __DIR__ . '/vhosts.json');
defined('VHOSTS_CONF') || define('VHOSTS_CONF', APACHE_DIR . '/conf/extra/httpd-manager-vhosts.conf');
defined('VHOSTS_INCLUDE_IN') || define('VHOSTS_INCLUDE_IN', APACHE_DIR . '/conf/extra/httpd-vhosts.conf');
const VHOSTS_INCLUDE = 'IncludeOptional "conf/extra/httpd-manager-vhosts.conf"';
const HOSTS_FILE = 'C:/Windows/System32/drivers/etc/hosts';
const HOST_PATTERN = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/';
// La page de config a sa propre origine : un lab de htdocs (servi sur localhost) ne peut ni la lire ni la piloter.
const MANAGER_HOST = 'manager.localhost';
// À changer quand le gabarit de renderConf() change : le hash change aussi et le bandeau demande un redémarrage.
const CONF_VERSION = '8';

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

// Nom d'hôte demandé, sans le port. Le vérifier protège contre le DNS rebinding : un site malveillant qui fait
// pointer son propre domaine vers 127.0.0.1 arrive sur Apache avec son nom à lui dans l'en-tête Host.
function requestHost(): string
{
    return strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
}

function isLocalClient(): bool
{
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
}

function isLocalhostName(string $host): bool
{
    return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
}

// Requête envoyée par une page de la même origine (ou tapée dans la barre d'adresse), pas par un autre site.
function isSameOriginRequest(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    $fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
    return ($origin === null || $origin === 'http://' . ($_SERVER['HTTP_HOST'] ?? ''))
        && ($fetchSite === null || $fetchSite === 'same-origin');
}

// Any TLS request: the only 443 vhost of XAMPP serves the whole htdocs, whatever the host name.
function isHttps(): bool
{
    return !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['', 'off'], true)
        || ($_SERVER['REQUEST_SCHEME'] ?? '') === 'https';
}

// The conf on disk already declares manager.localhost: Apache only has to be restarted.
function isManagerVhostDeclared(): bool
{
    return is_file(VHOSTS_CONF)
        && preg_match('/^\s*ServerName ' . preg_quote(MANAGER_HOST, '/') . '\s*$/m', (string) file_get_contents(VHOSTS_CONF))
        && isIncludeActive((string) @file_get_contents(VHOSTS_INCLUDE_IN));
}

/**
 * Who may open the config page. It must only be shown on an origin that the labs do not share: the
 * manager.localhost vhost of the generated conf, recognised by the MANAGER_ORIGIN variable it sets.
 *
 * status: 200 (shown), 302 (text is the address to go to), 403 (text is the reason).
 *
 * @return array{status: int, text: string}
 */
function configPageAccess(): array
{
    $managerUrl = 'http://' . MANAGER_HOST . '/config.php';
    $onLocalhost = isLocalhostName(requestHost());
    if (!isLocalClient() || (!$onLocalhost && requestHost() !== MANAGER_HOST)) {
        return ['status' => 403, 'text' => "Accessible uniquement depuis $managerUrl"];
    }
    // En HTTPS, les labs sont servis sur la même origine que cette page, même sous le nom manager.localhost.
    if (isHttps()) {
        return ['status' => 403, 'text' => "Pas de HTTPS pour cette page : ouvrez $managerUrl"];
    }
    // Only the default vhost sets MANAGER_CONF_VERSION, since the version that added manager.localhost.
    $defaultVhostLoaded = isset($_SERVER['MANAGER_CONF_VERSION']);
    if ($onLocalhost) {
        if ($defaultVhostLoaded) {
            return ['status' => 302, 'text' => $managerUrl];
        }
        // Installation neuve : la page reste ouverte sur localhost le temps d'enregistrer une première fois,
        // sinon on ne pourrait jamais générer manager.localhost.
        return isManagerVhostDeclared()
            ? ['status' => 403, 'text' => "La configuration est enregistrée : redémarrez Apache, puis ouvrez $managerUrl"]
            : ['status' => 200, 'text' => ''];
    }
    // Confs generated before version 6 do not set MANAGER_ORIGIN: there, MANAGER_VHOSTS without the variable of the
    // default vhost can only come from the manager.localhost vhost.
    if (isset($_SERVER['MANAGER_ORIGIN']) || (isset($_SERVER['MANAGER_VHOSTS']) && !$defaultVhostLoaded)) {
        return ['status' => 200, 'text' => ''];
    }
    return ['status' => 403, 'text' => isManagerVhostDeclared()
        ? "Apache n'a pas encore chargé " . MANAGER_HOST . ' : redémarrez-le, puis rechargez cette page.'
        : 'Apache ne connaît pas encore ' . MANAGER_HOST . ' : ouvrez http://localhost/manager/config.php'];
}

function projectNames(): array
{
    $names = [];
    foreach (scandir(ROOT) as $entry) {
        if ($entry[0] !== '.' && $entry !== 'manager' && is_dir(ROOT . '/' . $entry)) {
            $names[] = $entry;
        }
    }
    usort($names, 'strcasecmp');
    return $names;
}

function loadVhosts(): array
{
    return readVhosts()['vhosts'];
}

/**
 * vhosts.json with what had to be left out of it, so that the pages can say it instead of dropping it silently.
 *
 * @return array{vhosts: array<mixed>, rejected: array<mixed>, unreadable: bool} rejected: see inspectVhosts()
 */
function readVhosts(): array
{
    $raw = is_file(VHOSTS_FILE) ? json_decode((string) file_get_contents(VHOSTS_FILE), true) : [];
    return inspectVhosts(is_array($raw) ? $raw : [], projectNames()) + ['unreadable' => !is_array($raw)];
}

/**
 * vhosts.json est relu à chaque page puis sert à écrire la conf d'Apache et des liens : une entrée modifiée à la
 * main (ou d'un projet supprimé) repasse par les mêmes règles que le formulaire, et est écartée si elle les viole.
 *
 * @return array{vhosts: array<mixed>, rejected: array<mixed>} rejected: project => [reason, entry, exists (its folder)]
 */
function inspectVhosts(array $raw, array $projects): array
{
    $entries = array_filter($raw, 'is_array');
    [$vhosts, $errors] = validateVhosts($entries, array_values(array_intersect($projects, array_keys($entries))));
    $rejected = [];
    foreach ($raw as $project => $entry) {
        $exists = in_array((string) $project, $projects, true);
        $reason = match (true) {
            !$exists => 'le dossier du projet n\'existe plus (supprimé ou renommé)',
            !is_array($entry) => 'entrée illisible',
            default => $errors[$project] ?? null,
        };
        if ($reason !== null) {
            $rejected[$project] = ['reason' => $reason, 'entry' => is_array($entry) ? $entry : [], 'exists' => $exists];
        }
    }
    return ['vhosts' => array_diff_key($vhosts, $errors), 'rejected' => $rejected];
}

// Champ d'une entrée du formulaire ou de vhosts.json : une valeur imbriquée (fichier retouché) compte comme vide.
function vhostField(array $entry, string $key): string
{
    return is_scalar($entry[$key] ?? null) ? (string) $entry[$key] : '';
}

// Le lien direct, quand il est donné, mène au projet là où il tourne vraiment (ex. un conteneur Docker en HTTPS).
function vhostUrl(array $vhost): string
{
    $url = $vhost['url'] ?? null;
    return is_string($url) && validUrl($url) ? $url : 'http://' . $vhost['host'] . '/';
}

// Le dossier web doit rester dans le projet une fois les liens résolus : une jonction NTFS ou un lien symbolique
// pointant ailleurs ferait servir par Apache un dossier hors de htdocs.
function isInsideProject(string $project, string $root): bool
{
    $base = realpath(ROOT . "/$project");
    $target = realpath(ROOT . "/$project/$root");
    return $base !== false && $target !== false && is_dir($target)
        && str_starts_with($target . DIRECTORY_SEPARATOR, $base . DIRECTORY_SEPARATOR);
}

// « $ » is refused: Apache replaces ${NAME} in its conf by the value of an environment variable, which the redirect
// would then give away.
function validUrl(string $url): bool
{
    $parts = parse_url($url);
    return $parts !== false && in_array($parts['scheme'] ?? '', ['http', 'https'], true) && ($parts['host'] ?? '') !== ''
        && !preg_match('/[\s"<>\\\\$\x00-\x1f\x7f]/', $url);
}

function suggestedHost(string $project): string
{
    // Les accents courants deviennent leur lettre de base (intl n'est pas activé dans XAMPP).
    $name = strtr(mb_strtolower($project, 'UTF-8'), [
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ñ' => 'n', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o', 'œ' => 'oe',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss',
    ]);
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', $name), '-');
    // Un nom sans aucune lettre latine (ex. en japonais) donnerait « .localhost », qui n'est pas un domaine.
    return ($slug !== '' ? $slug : 'projet') . '.localhost';
}

// Les *.localhost pointent déjà sur 127.0.0.1 dans les navigateurs ; les autres domaines doivent être dans le fichier hosts.
function needsHostsEntry(string $host, ?string $hosts = null): bool
{
    if (str_ends_with($host, '.localhost')) {
        return false;
    }
    $hosts ??= (string) @file_get_contents(HOSTS_FILE);
    // Le nom peut être suivi d'un espace, d'un commentaire collé (« nom#note ») ou de la fin de ligne.
    return !preg_match('/^\s*(127\.0\.0\.1|::1)\s+([^#\n]*\s)?' . preg_quote($host, '/') . '(?:\s|#|$)/mi', $hosts);
}

/**
 * Valide les vhosts envoyés par le formulaire. Seuls les dossiers existants de htdocs sont acceptés.
 * @return array{0: array, 1: array} [vhosts valides, erreurs par projet]
 */
function validateVhosts(array $input, array $projects): array
{
    $vhosts = [];
    $errors = [];
    $usedHosts = [];

    foreach ($projects as $project) {
        $entry = is_array($input[$project] ?? null) ? $input[$project] : [];
        $host = strtolower(trim(vhostField($entry, 'host')));
        $root = trim(str_replace('\\', '/', vhostField($entry, 'root')), " /");
        $port = trim(vhostField($entry, 'port'));
        $url = trim(vhostField($entry, 'url'));
        if ($host === '') {
            continue;
        }
        if (!preg_match(HOST_PATTERN, $host) || strlen($host) > 253) {
            $errors[$project] = 'Nom de domaine invalide (ex. ' . suggestedHost($project) . ').';
        } elseif ($host === 'localhost' || $host === MANAGER_HOST || isset($usedHosts[$host])) {
            $errors[$project] = "« $host » est déjà utilisé.";
        } elseif (str_ends_with($host, '.' . MANAGER_HOST)) {
            // Un site servi sous ce nom pourrait poser des cookies pour la page de config.
            $errors[$project] = 'Les domaines en .' . MANAGER_HOST . ' sont réservés.';
        } elseif (str_contains((string) $project, '${')) {
            // Le nom du dossier finit dans DocumentRoot : Apache y remplacerait ${NOM} par une de ses variables.
            $errors[$project] = 'Le nom du dossier contient « ${ », qu\'Apache interprète : renommez-le.';
        } elseif ($root !== '' && (!preg_match('#^[\w .-]+(/[\w .-]+)*$#u', $root)
                || in_array('..', explode('/', $root), true) || !isInsideProject($project, $root))) {
            $errors[$project] = "Le dossier « $root » n'existe pas dans le projet.";
        } elseif ($port !== '' && (!ctype_digit($port) || (int) $port < 1024 || (int) $port > 65535)) {
            $errors[$project] = 'Port invalide (entre 1024 et 65535).';
        } elseif ($url !== '' && !validUrl($url)) {
            $errors[$project] = 'Lien invalide (ex. https://' . suggestedHost($project) . ':8443/).';
        } elseif ($url !== '' && $port !== '') {
            $errors[$project] = 'Un lien direct ou un port, pas les deux.';
        }
        $usedHosts[$host] = true;
        $vhosts[$project] = ['host' => $host, 'root' => $root] + ($port !== '' ? ['port' => (int) $port] : [])
            + ($url !== '' ? ['url' => $url] : []);
    }

    return [$vhosts, $errors];
}

function configHash(array $vhosts): string
{
    return substr(sha1(CONF_VERSION . json_encode($vhosts)), 0, 12);
}

/**
 * What is left to do for the vhosts to be the ones Apache serves:
 *  - 'save': the generated conf is not the one of these vhosts (vhosts.json edited by hand, entry left out, new
 *    version of the manager). Restarting Apache would change nothing;
 *  - 'restart': the conf is right, but Apache has loaded another one (it exposes its hash with SetEnv);
 *  - 'ok': nothing. Also the case of a new installation, with neither vhosts nor conf.
 */
function vhostsState(array $vhosts): string
{
    $loaded = $_SERVER['MANAGER_VHOSTS'] ?? '';
    if (!is_file(VHOSTS_CONF)) {
        return $vhosts || $loaded !== '' ? 'save' : 'ok';
    }
    preg_match('/^\s*SetEnv MANAGER_VHOSTS (\w+)/m', (string) file_get_contents(VHOSTS_CONF), $m);
    $written = $m[1] ?? '';
    return match (true) {
        $written !== configHash($vhosts) => 'save',
        $written !== $loaded => 'restart',
        default => 'ok',
    };
}

// Garde une copie datée de vhosts.json quand l'enregistrement en perdrait une partie (fichier illisible, entrées
// écartées). Rend false si la copie échoue : il ne faut alors pas l'écraser.
function keepDamagedVhosts(): bool
{
    $read = readVhosts();
    return (!$read['unreadable'] && !$read['rejected'])
        || @copy(VHOSTS_FILE, VHOSTS_FILE . '.' . date('Ymd-His') . '.bak');
}

function renderConf(array $vhosts): string
{
    $htdocs = str_replace('\\', '/', realpath(ROOT));
    // Le vhost localhost est déclaré même sans aucun vhost : sinon un <VirtualHost *:80> écrit à la main
    // après l'include dans httpd-vhosts.conf deviendrait le vhost par défaut et prendrait http://localhost/.
    $hash = configHash($vhosts);
    $managerHost = MANAGER_HOST;
    $confVersion = CONF_VERSION;
    // Chaque vhost n'accepte que cette machine, même si Apache se remettait un jour à écouter sur le réseau
    // (Listen 80) : un proxy vers un service lié à 127.0.0.1 ne doit jamais devenir joignable de l'extérieur.
    // Les vhosts restent en *:80 : un vhost lié à une IP passerait avant les <VirtualHost *:80> écrits à la main.
    // AuthMerging And : un Require dans <Location> remplacerait sinon les interdictions déjà posées
    // (blocage de .git dans httpd.conf, « Require all denied » des .htaccess des projets) au lieu de s'y ajouter.
    $requireLocal = "<Location \"/\">\n        AuthMerging And\n        Require local\n    </Location>";
    $conf = <<<CONF
        # Généré par htdocs manager (manager/config.php) : ne pas modifier à la main.

        # Pages de mod_info et mod_status (httpd-info.conf) : elles montrent cette conf et les requêtes en cours à
        # toute page de localhost, donc aux labs. Fermées ici pour tous les vhosts, ceux écrits à la main compris.
        <LocationMatch "^/server-(status|info)">
            Require all denied
        </LocationMatch>

        # Vhost par défaut (le premier déclaré) : garde http://localhost/ sur htdocs.
        <VirtualHost *:80>
            ServerName localhost
            DocumentRoot "$htdocs"
            SetEnv MANAGER_VHOSTS $hash
            SetEnv MANAGER_CONF_VERSION {$confVersion}
            $requireLocal
            # Ce vhost répond à tout nom inconnu. Un site malveillant qui fait pointer son domaine vers 127.0.0.1
            # (DNS rebinding) lirait sinon htdocs et phpMyAdmin : seuls les noms de cette machine sont servis.
            <If "%{HTTP_HOST} !~ m#^((localhost|127\.0\.0\.1|\[::1\])(:[0-9]+)?)?$#i">
                Require all denied
            </If>
        </VirtualHost>

        # Page de config du manager, sur sa propre origine : les labs servis sur localhost ne peuvent pas la lire.
        <VirtualHost *:80>
            ServerName $managerHost
            DocumentRoot "$htdocs/manager"
            DirectoryIndex config.php
            SetEnv MANAGER_VHOSTS $hash
            SetEnv MANAGER_ORIGIN 1
            # Rien d'autre que les fichiers du manager : phpMyAdmin et les autres alias de XAMPP, posés au niveau
            # serveur, partageraient sinon l'origine de la page de config.
            <LocationMatch "^/(?!(config\.php|index\.php|style\.css|favicon\.svg)?$)">
                Require all denied
            </LocationMatch>
            $requireLocal
        </VirtualHost>

        CONF;
    // Modules du relais à deux membres, chargés ici pour ne pas toucher à httpd.conf.
    if (array_filter($vhosts, fn(array $v): bool => isset($v['port']))) {
        $conf .= "\n# Modules du relais vers les serveurs des projets (127.0.0.1 puis [::1] en secours).\n";
        foreach (['slotmem_shm', 'proxy_balancer', 'lbmethod_byrequests'] as $module) {
            $conf .= "<IfModule !mod_$module.c>\n    LoadModule {$module}_module modules/mod_$module.so\n</IfModule>\n";
        }
    }
    foreach ($vhosts as $project => $vhost) {
        // Projet qui tourne ailleurs (ex. dans Docker) : le domaine redirige vers son lien direct.
        if (isset($vhost['url'])) {
            $conf .= <<<CONF

                # $project (redirigé vers {$vhost['url']})
                <VirtualHost *:80>
                    ServerName {$vhost['host']}
                    Redirect 302 / "{$vhost['url']}"
                    $requireLocal
                </VirtualHost>

                CONF;
            continue;
        }
        // Projet servi par son propre serveur (ex. une autre version de PHP) : Apache relaie les requêtes.
        // Deux membres : 127.0.0.1, puis [::1] en secours (status=+H) pour les serveurs de dev liés à ::1 seulement
        // (ng serve, Vite...). Pas de « localhost » : Windows le résout d'abord en ::1, et une connexion refusée y met
        // 2 s à échouer, à chaque nouvelle connexion vers un serveur lié à 127.0.0.1 seulement.
        // upgrade=websocket relaie aussi les WebSockets (rechargement automatique des serveurs de dev).
        if (isset($vhost['port'])) {
            $balancer = 'balancer://' . $vhost['host'];
            $conf .= <<<CONF

                # $project (serveur sur le port {$vhost['port']})
                <VirtualHost *:80>
                    ServerName {$vhost['host']}
                    ProxyPreserveHost On
                    <Proxy "$balancer">
                        BalancerMember http://127.0.0.1:{$vhost['port']} upgrade=websocket
                        BalancerMember http://[::1]:{$vhost['port']} upgrade=websocket status=+H
                    </Proxy>
                    ProxyPass / $balancer/
                    ProxyPassReverse / $balancer/
                    $requireLocal
                </VirtualHost>

                CONF;
            continue;
        }
        $docRoot = rtrim("$htdocs/$project/{$vhost['root']}", '/');
        $conf .= <<<CONF

            # $project
            <VirtualHost *:80>
                ServerName {$vhost['host']}
                DocumentRoot "$docRoot"
                $requireLocal
            </VirtualHost>

            CONF;
    }
    return $conf;
}

/** @return array{0: bool, 1: string} [syntaxe OK, sortie de httpd -t] */
function testApacheConfig(): array
{
    // Lancé depuis Apache, httpd.exe hérite de AP_PARENT_PID et se prend pour un processus enfant :
    // on retire les variables AP_* pour qu'il fasse un simple test de syntaxe.
    $env = array_filter(getenv(), fn($key) => !str_starts_with(strtoupper($key), 'AP_'), ARRAY_FILTER_USE_KEY);
    // ['redirect', 1] (stderr vers stdout) est valide depuis PHP 7.4 mais absent des définitions de PHPStan.
    $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    // @phpstan-ignore argument.type
    $proc = proc_open([realpath(APACHE_DIR . '/bin/httpd.exe'), '-t'], $descriptors, $pipes, realpath(APACHE_DIR), $env);
    if (!is_resource($proc)) {
        return [false, 'Impossible de lancer httpd.exe -t.'];
    }
    $output = trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    return [proc_close($proc) === 0, $output];
}

// Écrit dans un fichier temporaire voisin puis le renomme : un lecteur voit l'ancien contenu ou le nouveau,
// jamais un fichier à moitié écrit (plantage, disque plein, lecture pendant l'écriture).
function writeFileAtomic(string $path, string $data): bool
{
    $dir = dirname($path);
    $tmp = @tempnam($dir, 'mgr');
    if ($tmp === false) {
        return false;
    }
    // tempnam() se rabat sur le dossier temporaire du système si $dir n'est pas inscriptible :
    // le renommage ne serait alors plus atomique.
    if (realpath(dirname($tmp)) !== realpath($dir)
        || @file_put_contents($tmp, $data) !== strlen($data) || !@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

// Remet un fichier dans l'état lu avant une modification (null : il n'existait pas).
function restoreFile(string $path, ?string $previous): void
{
    $previous === null ? @unlink($path) : writeFileAtomic($path, $previous);
}

// La ligne d'include compte seulement si elle n'est pas commentée.
function isIncludeActive(string $includer): bool
{
    $file = preg_quote('conf/extra/httpd-manager-vhosts.conf', '/');
    return (bool) preg_match('/^[ \t]*IncludeOptional[ \t]+"?' . $file . '"?[ \t]*\r?$/mi', $includer);
}

/**
 * Config form submission (config.php): origin and CSRF checks, validation, then the save step, which is
 * injected so that the tests never run httpd -t nor write the Apache conf.
 *
 * status: 403 or 400 (refused, text is the reason), 303 (saved, text is the message to flash),
 * 200 (form shown again with its errors, text is the save error if any).
 *
 * @param array<mixed> $post
 * @param list<string> $projects
 * @param callable(array<string, array<string, mixed>>): ?string $save
 * @return array{status: int, text: string, errors: array<mixed>, form: array<mixed>}
 */
function handleConfigPost(array $post, string $csrf, array $projects, callable $save): array
{
    // On top of the token: a form sent from another origin (a lab on localhost) is refused.
    if (!isSameOriginRequest()) {
        return ['status' => 403, 'text' => 'Requête venant d\'une autre origine, refusée.', 'errors' => [], 'form' => []];
    }
    if (!hash_equals($csrf, (string) ($post['csrf'] ?? ''))) {
        return ['status' => 400, 'text' => 'Jeton de formulaire invalide, rechargez la page.', 'errors' => [], 'form' => []];
    }
    $input = is_array($post['vhosts'] ?? null) ? $post['vhosts'] : [];
    [$vhosts, $errors] = validateVhosts($input, $projects);
    if ($errors) {
        return ['status' => 200, 'text' => '', 'errors' => $errors, 'form' => $input];
    }
    $error = $save($vhosts);
    if ($error === null) {
        return ['status' => 303, 'text' => 'Vhosts enregistrés (' . count($vhosts) . ').', 'errors' => [], 'form' => []];
    }
    return ['status' => 200, 'text' => $error, 'errors' => [], 'form' => $input];
}

/**
 * Écrit la conf Apache et vhosts.json. Retourne un message d'erreur, ou null si tout s'est bien passé.
 *
 * @param (callable(): array{0: bool, 1: string})|null $check replaces testApacheConfig() in the tests
 */
function saveVhosts(array $vhosts, ?callable $check = null): ?string
{
    if (!keepDamagedVhosts()) {
        return 'Impossible de garder une copie de ' . VHOSTS_FILE . ", rien n'a été modifié.";
    }
    $includer = (string) @file_get_contents(VHOSTS_INCLUDE_IN);
    if (!isIncludeActive($includer)
        && @file_put_contents(VHOSTS_INCLUDE_IN, "\n# Vhosts gérés par htdocs manager\n" . VHOSTS_INCLUDE . "\n", FILE_APPEND) === false) {
        return 'Impossible de modifier ' . VHOSTS_INCLUDE_IN . '.';
    }

    $previous = is_file(VHOSTS_CONF) ? (string) file_get_contents(VHOSTS_CONF) : null;
    if (!writeFileAtomic(VHOSTS_CONF, renderConf($vhosts))) {
        return 'Impossible d\'écrire ' . VHOSTS_CONF . '.';
    }

    // On ne garde la nouvelle conf que si Apache l'accepte, sinon il refuserait de redémarrer.
    [$ok, $output] = ($check ?? testApacheConfig(...))();
    if (!$ok) {
        restoreFile(VHOSTS_CONF, $previous);
        return "Apache refuse la configuration, rien n'a été modifié :\n$output";
    }

    // La conf et vhosts.json doivent rester d'accord : si le second ne s'écrit pas, la première revient en arrière.
    $json = json_encode($vhosts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false || !writeFileAtomic(VHOSTS_FILE, $json)) {
        restoreFile(VHOSTS_CONF, $previous);
        return 'Impossible d\'écrire ' . VHOSTS_FILE . ", rien n'a été modifié.";
    }
    return null;
}
