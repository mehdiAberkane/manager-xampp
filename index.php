<?php
// Manager : liste les projets de htdocs avec leur techno principale et leur dernière modification.

require_once __DIR__ . '/vhosts.php';
require_once __DIR__ . '/scan.php';

// La liste révèle les projets, les versions et les ports : réservée à cette machine, via localhost.
// Le contrôle du Host bloque le DNS rebinding (un site malveillant qui fait pointer son domaine sur 127.0.0.1).
if (!isLocalClient() || !isLocalhostName(requestHost())) {
    // Sur manager.localhost, seule la page de config a sa place : la liste est sur localhost.
    if (isLocalClient() && requestHost() === MANAGER_HOST) {
        header('Location: http://localhost/', true, 302);
        exit;
    }
    http_response_code(403);
    exit('Accessible uniquement depuis http://localhost/');
}

$nonce = base64_encode(random_bytes(16));
// style-src 'unsafe-inline' : chaque fiche porte sa couleur de techno dans un attribut style.
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self'; "
    . "script-src 'nonce-$nonce'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

const CACHE_TTL = 600;
// Délai minimum entre deux scans forcés : même un envoi répété du formulaire ne peut pas saturer le disque.
const REFRESH_COOLDOWN = 10;

const TECH_COLORS = [
    'WordPress' => '#21759b', 'PHP' => '#777bb4', 'Symfony' => '#5a5a5a', 'Laravel' => '#f05340',
    'JavaScript' => '#d4b400', 'TypeScript' => '#3178c6', 'Node.js' => '#3c873a', 'Express' => '#3c873a',
    'React' => '#149eca', 'Angular' => '#dd0031', 'Vue.js' => '#41b883', 'Electron' => '#47848f',
    'Python' => '#3572a5', 'Java' => '#b07219', 'Kotlin' => '#a97bff', 'HTML/CSS' => '#e34c26',
    'PowerShell' => '#2a5aa8', 'Shell' => '#4eaa25', 'Extension Chrome' => '#4285f4',
    'Go' => '#00add8', 'Ruby' => '#cc342d', 'C#' => '#68217a', 'C' => '#555555', 'C++' => '#f34b7d',
    'Rust' => '#dea584', 'Markdown' => '#083fa1', 'Tauri' => '#24c8db', 'Next.js' => '#5a5a5a',
    'Nuxt' => '#00a86b', 'Svelte' => '#ff3e00', 'NestJS' => '#e0234e',
];

// Le scan complet est lent sous Windows : on garde le résultat en cache quelques minutes.
$cacheFile = sys_get_temp_dir() . '/htdocs-manager-cache.json';
$cache = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
if (!isValidCache($cache)) {
    // Fichier tronqué, d'une ancienne version ou modifié à la main : on refait le scan.
    $cache = null;
}

// Le scan forcé passe par un POST envoyé depuis cette page : une balise <img> ou un lien sur un autre site
// (qui ne peuvent faire qu'un GET, ou un POST d'une autre origine) ne peut plus le déclencher.
$forceRefresh = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['refresh']) && isSameOriginRequest()
    && !($cache && time() - $cache['at'] < REFRESH_COOLDOWN);

if (!$forceRefresh && $cache && time() - $cache['at'] < CACHE_TTL) {
    $projects = $cache['projects'];
    $scannedAt = $cache['at'];
} else {
    $projects = [];
    foreach (projectNames() as $name) {
        $projects[] = ['name' => $name] + scanProject(ROOT . '/' . $name);
    }
    $scannedAt = time();
    $versions = stackVersions();
    writeFileAtomic($cacheFile, (string) json_encode(['at' => $scannedAt, 'projects' => $projects, 'versions' => $versions]));
}
$versions ??= $cache['versions'] ?? stackVersions();

// Après un POST, on revient en GET : actualiser la page ne renvoie pas le formulaire.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Location: ' . strtok($_SERVER['REQUEST_URI'] ?? '/', '?'), true, 303);
    exit;
}

$techs = array_count_values(array_column($projects, 'tech'));
arsort($techs);

$vhosts = loadVhosts();

?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manager htdocs</title>
    <link rel="icon" type="image/svg+xml" href="/manager/favicon.svg">
    <link rel="stylesheet" href="/manager/style.css">
</head>
<body>
<header>
    <h1><span>htdocs</span> manager</h1>
    <div class="versions">
        <?php foreach ($versions as $name => $version): ?>
            <span class="version"><?= h($name) ?> <b><?= h($version) ?></b></span>
        <?php endforeach; ?>
    </div>
    <!-- Un div et non un p : le navigateur ferme un <p> dès qu'il rencontre un <form>, ce qui renvoyait
         le bouton « rafraîchir » à la ligne (MAN-12). -->
    <div class="sub"><?= count($projects) ?> projets &middot; <a href="/manager/config.php">vhosts</a>
        &middot; <a href="/dashboard/">dashboard XAMPP</a> &middot; <a href="/phpmyadmin/">phpMyAdmin</a>
        &middot; analysé à <?= date('H:i', $scannedAt) ?>
        (<form method="post" class="inline-form"><button type="submit" name="refresh" value="1" class="link-btn">rafraîchir</button></form>)</div>
    <?php if (!isApplied($vhosts)): ?>
        <div class="banner">Les vhosts ont changé : redémarrez Apache (XAMPP Control Panel &rarr; Apache &rarr; Stop puis Start).</div>
    <?php endif; ?>
    <div class="toolbar">
        <input type="search" id="q" placeholder="Rechercher un projet…" autofocus>
        <select id="tech">
            <option value="">Toutes les technos</option>
            <?php foreach ($techs as $tech => $n): ?>
                <option value="<?= h($tech) ?>"><?= h($tech) ?> (<?= $n ?>)</option>
            <?php endforeach; ?>
        </select>
        <select id="sort">
            <option value="name">Nom (A-Z)</option>
            <option value="date">Plus récents</option>
        </select>
    </div>
</header>
<main class="grid" id="grid">
    <?php foreach ($projects as $p):
        $vhost = $vhosts[$p['name']] ?? null;
        // Vérifié à chaque affichage (hors cache) : .git est un dossier, ou un fichier pour un worktree/sous-module.
        $isGit = file_exists(ROOT . '/' . $p['name'] . '/.git');
        ?>
        <a class="card" style="--tech: <?= TECH_COLORS[$p['tech']] ?? '#888' ?>"
           <?php if ($vhost): ?>href="<?= h(vhostUrl($vhost)) ?>" target="_blank" rel="noopener"
           <?php else: ?>href="/<?= rawurlencode($p['name']) ?>/"<?php endif; ?>
           data-name="<?= h(strtolower($p['name'])) ?>" data-tech="<?= h($p['tech']) ?>" data-mtime="<?= $p['mtime'] ?>">
            <div class="name"><?= h($p['name']) ?></div>
            <div class="labels">
                <span class="badge"><?= h($p['tech']) ?></span>
                <?php if ($isGit): ?><span class="badge badge-git" title="Projet versionné avec git">git</span><?php endif; ?>
            </div>
            <?php if ($vhost): ?>
                <div class="vhost"><?= h($vhost['host']) ?> &#8599;</div>
            <?php endif; ?>
            <div class="date" title="<?= $p['files'] ?><?= $p['truncated'] ? '+' : '' ?> fichiers analysés">
                Modifié le <?= date('d/m/Y à H:i', $p['mtime']) ?> &middot; <?= relativeDate($p['mtime']) ?>
            </div>
        </a>
    <?php endforeach; ?>
    <p class="empty" id="empty">Aucun projet ne correspond.</p>
</main>
<script nonce="<?= h($nonce) ?>">
    const grid = document.getElementById('grid');
    const cards = [...grid.querySelectorAll('.card')];
    const q = document.getElementById('q'), tech = document.getElementById('tech'), sort = document.getElementById('sort');

    function update() {
        const term = q.value.trim().toLowerCase();
        let visible = 0;
        cards.forEach(c => {
            const show = c.dataset.name.includes(term) && (!tech.value || c.dataset.tech === tech.value);
            c.style.display = show ? '' : 'none';
            visible += show;
        });
        document.getElementById('empty').style.display = visible ? 'none' : 'block';
    }

    function reorder() {
        const by = sort.value;
        cards.sort((a, b) => (by === 'date' ? b.dataset.mtime - a.dataset.mtime : 0)
            || a.dataset.name.localeCompare(b.dataset.name));
        cards.forEach(c => grid.insertBefore(c, document.getElementById('empty')));
    }

    // Les filtres sont mémorisés dans le navigateur pour survivre à l'actualisation.
    const STORAGE_KEY = 'htdocs-manager-filters';

    function save() {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify({q: q.value, tech: tech.value, sort: sort.value}));
        } catch (e) {}
    }

    function restore() {
        try {
            const saved = JSON.parse(localStorage.getItem(STORAGE_KEY)) || {};
            q.value = saved.q || '';
            if ([...tech.options].some(o => o.value === saved.tech)) tech.value = saved.tech;
            if ([...sort.options].some(o => o.value === saved.sort)) sort.value = saved.sort;
        } catch (e) {}
    }

    q.addEventListener('input', () => { update(); save(); });
    tech.addEventListener('change', () => { update(); save(); });
    sort.addEventListener('change', () => { reorder(); save(); });

    restore();
    reorder();
    update();
</script>
</body>
</html>
