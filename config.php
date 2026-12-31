<?php
// Configuration des vhosts : un nom de domaine (et éventuellement un dossier web) par projet.

require_once __DIR__ . '/vhosts.php';

// Cette page modifie la conf d'Apache. Les labs de htdocs, volontairement vulnérables, sont servis sur
// http://localhost/ : une XSS dans l'un d'eux pourrait lire cette page (et son jeton CSRF) si elle était sur
// la même origine. Elle est donc servie sur sa propre origine, http://manager.localhost/.
$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; script-src 'nonce-$nonce'; "
    . "form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$managerUrl = 'http://' . MANAGER_HOST . '/config.php';
$onLocalhost = isLocalhostName(requestHost());
$access = configPageAccess();
if ($access['status'] === 302) {
    header('Location: ' . $access['text'], true, 302);
    exit;
}
if ($access['status'] !== 200) {
    http_response_code($access['status']);
    exit($access['text']);
}

ini_set('session.use_strict_mode', '1');
session_name('MANAGER_SESSID');
session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

$projects = projectNames();
$read = readVhosts();
$vhosts = $read['vhosts'];
// Une entrée écartée garde sa ligne remplie, avec sa raison : une ligne vide l'effacerait au prochain enregistrement.
$editable = array_filter($read['rejected'], fn(array $r): bool => $r['exists']);
$gone = array_diff_key($read['rejected'], $editable);
$form = $vhosts + array_map(fn(array $r): array => $r['entry'], $editable);
$rowErrors = array_map(fn(array $r): string => ucfirst($r['reason']), $editable);
$errors = [];
$message = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $result = handleConfigPost($_POST, $_SESSION['csrf'], $projects, saveVhosts(...));
    if ($result['status'] === 403 || $result['status'] === 400) {
        http_response_code($result['status']);
        exit($result['text']);
    }
    if ($result['status'] === 303) {
        $_SESSION['flash'] = ['ok', $result['text']];
        header('Location: config.php', true, 303);
        exit;
    }
    $errors = $result['errors'];
    if ($result['text'] !== '') {
        $message = ['error', $result['text']];
    }
    $form = $result['form'];
    $rowErrors = $errors;
}
$state = vhostsState($vhosts);
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Vhosts htdocs</title>
    <!-- Chemins relatifs : la page est servie à la racine de manager.localhost, ou sous /manager/ à l'installation. -->
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="stylesheet" href="style.css">
</head>
<body>
<header>
    <h1><span>htdocs</span> vhosts</h1>
    <p class="sub"><a href="http://localhost/">&larr; retour aux projets</a> &middot; <?= count($vhosts) ?> vhost(s) configuré(s)</p>

    <?php if ($message): ?>
        <div class="banner <?= h($message[0]) ?>"><?= h($message[1]) ?></div>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="banner error">Certaines lignes sont invalides, rien n'a été enregistré.</div>
    <?php elseif ($state === 'save'): ?>
        <div class="banner">La conf d'Apache ne correspond pas aux vhosts ci-dessous : vérifiez-les, puis enregistrez.</div>
    <?php elseif ($state === 'restart'): ?>
        <div class="banner">Redémarrez Apache pour appliquer les changements : XAMPP Control Panel &rarr; Apache &rarr; Stop puis Start.</div>
    <?php endif; ?>
    <?php if ($read['unreadable']): ?>
        <div class="banner error">Le fichier <?= h(basename(VHOSTS_FILE)) ?> est illisible : ses vhosts ne peuvent pas être affichés. Réparez-le à la main,
            ou enregistrez pour repartir de zéro (une copie datée est gardée à côté).</div>
    <?php endif; ?>
    <?php if ($editable && !$errors): ?>
        <div class="banner error">Vhosts à corriger (leur ligne en donne la raison) : <?= h(implode(', ', array_keys($editable))) ?>.</div>
    <?php endif; ?>
    <?php if ($gone): ?>
        <div class="banner">Vhosts dont le dossier n'existe plus, retirés au prochain enregistrement (une copie datée est gardée) :
            <?= h(implode(', ', array_map(fn($name): string => $name . ' (' . vhostField($gone[$name]['entry'], 'host') . ')', array_keys($gone)))) ?>.</div>
    <?php endif; ?>
    <?php if ($onLocalhost): ?>
        <div class="banner">Cette page doit passer sur sa propre adresse, <?= h($managerUrl) ?>, pour être isolée des labs de htdocs.
            Enregistrez (même sans rien changer), redémarrez Apache, puis rouvrez-la : elle y sera redirigée.</div>
    <?php endif; ?>

    <p class="sub">
        Les domaines en <b>.localhost</b> fonctionnent directement dans Chrome, Edge et Firefox.
        Pour un autre domaine, il faut ajouter une ligne dans le fichier hosts de Windows (droits administrateur).
        Laissez le domaine vide pour supprimer un vhost.
    </p>
    <div class="toolbar">
        <input type="search" id="q" placeholder="Rechercher un projet…">
    </div>
</header>

<form method="post" class="config">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
    <table>
        <thead>
        <tr><th>Projet</th><th>Nom de domaine</th><th>Dossier web (optionnel)</th><th>Port du serveur (optionnel)</th><th>Lien direct (optionnel)</th><th>État</th></tr>
        </thead>
        <tbody>
        <?php foreach ($projects as $project):
            $entry = is_array($form[$project] ?? null) ? $form[$project] : [];
            $host = vhostField($entry, 'host');
            $root = vhostField($entry, 'root');
            $port = vhostField($entry, 'port');
            $url = vhostField($entry, 'url');
            $saved = $vhosts[$project] ?? null;
            $field = 'vhosts[' . h($project) . ']';
            ?>
            <tr data-name="<?= h(strtolower($project)) ?>">
                <td class="project"><?= h($project) ?></td>
                <td>
                    <input type="text" name="<?= $field ?>[host]" value="<?= h($host) ?>"
                           placeholder="<?= h(suggestedHost($project)) ?>" spellcheck="false" autocomplete="off">
                    <?php if (isset($rowErrors[$project])): ?>
                        <div class="hint error"><?= h($rowErrors[$project]) ?></div>
                    <?php elseif ($saved && needsHostsEntry($saved['host'])): ?>
                        <div class="hint warn">À ajouter dans le fichier hosts : 127.0.0.1 <?= h($saved['host']) ?></div>
                    <?php endif; ?>
                    <?php if (!isset($rowErrors[$project])): ?>
                        <!-- Toujours présent, affiché seulement quand le domaine est vide (voir le script plus bas). -->
                        <button type="button" class="link-btn suggest" <?= $host !== '' ? 'hidden' : '' ?>
                                data-root="<?= is_dir(ROOT . "/$project/public") ? 'public' : '' ?>">Utiliser <?= h(suggestedHost($project)) ?></button>
                    <?php endif; ?>
                </td>
                <td>
                    <input type="text" name="<?= $field ?>[root]" value="<?= h($root) ?>"
                           placeholder="<?= is_dir(ROOT . "/$project/public") ? 'public' : 'racine du projet' ?>" spellcheck="false" autocomplete="off">
                </td>
                <td>
                    <input type="text" name="<?= $field ?>[port]" value="<?= h($port) ?>" inputmode="numeric"
                           placeholder="Apache" spellcheck="false" autocomplete="off">
                </td>
                <td>
                    <input type="url" name="<?= $field ?>[url]" value="<?= h($url) ?>"
                           placeholder="https://…" spellcheck="false" autocomplete="off">
                </td>
                <td class="status">
                    <?php if ($saved): ?>
                        <a href="<?= h(vhostUrl($saved)) ?>" target="_blank" rel="noopener">Ouvrir &#8599;</a>
                    <?php else: ?>
                        <span class="hint">&mdash;</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="save-bar"><button type="submit">Enregistrer</button></div>
</form>
<script nonce="<?= h($nonce) ?>">
    const rows = [...document.querySelectorAll('tbody tr')];
    document.getElementById('q').addEventListener('input', e => {
        const term = e.target.value.trim().toLowerCase();
        rows.forEach(r => r.style.display = r.dataset.name.includes(term) ? '' : 'none');
    });

    // « Utiliser xxx.localhost » remplit le domaine, et le dossier public/ s'il existe. Le bouton se cache dès
    // que le domaine est rempli et revient si on le vide.
    document.querySelectorAll('.suggest').forEach(btn => {
        const [host, root] = btn.closest('tr').querySelectorAll('input');
        const toggle = () => btn.hidden = host.value.trim() !== '';
        host.addEventListener('input', toggle);
        btn.addEventListener('click', () => {
            host.value = host.placeholder;
            if (!root.value) root.value = btn.dataset.root;
            toggle();
        });
    });
</script>
</body>
</html>
