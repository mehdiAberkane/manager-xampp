# htdocs manager

Petite page d'accueil pour XAMPP qui liste tous les dossiers de `htdocs` sous forme de fiches.

Chaque fiche affiche :

- le **nom du dossier** (la fiche entière est un lien vers `http://localhost/<dossier>/`, ou vers son vhost dans un nouvel onglet s'il en a un) ;
- la **techno prédominante** (badge coloré) ;
- la **date de dernière modification** (date exacte + durée relative).

## Accès

- http://localhost/ : le fichier `htdocs/index.php` inclut directement le manager ;
- http://localhost/manager/ : accès direct.

Le dashboard XAMPP d'origine reste accessible via le lien en haut de page (`/dashboard/`).

## Fonctionnalités

- Versions de XAMPP, PHP et MySQL/MariaDB affichées en haut de page.
- Recherche par nom de dossier.
- Filtre par techno (avec le nombre de projets par techno).
- Tri par nom (par défaut) ou par date de modification.
- Les filtres sont mémorisés dans le `localStorage` du navigateur et retrouvés après actualisation.
- Mode clair / sombre selon le réglage du système.

## Vhosts

La page http://manager.localhost/config.php (lien **vhosts** en haut du manager ; `http://localhost/manager/config.php` y redirige) permet de donner un nom de domaine à chaque projet :

- **Nom de domaine** : par exemple `mon-projet.localhost`. Le bouton « Utiliser … » propose un nom à partir du dossier. Laisser vide pour supprimer le vhost.
- **Dossier web** (optionnel) : sous-dossier servi par Apache, par exemple `public` pour Symfony ou Laravel (proposé automatiquement si `public/` existe).
- **Port du serveur** (optionnel) : pour un projet qui tourne sur son propre serveur (par exemple `php -S 127.0.0.1:8056 -t public` avec une autre version de PHP que celle de XAMPP). Apache relaie alors le domaine vers `http://127.0.0.1:<port>/`, ou vers `http://[::1]:<port>/` si rien n'y répond, au lieu de servir le dossier : le serveur peut écouter sur `127.0.0.1` comme sur `[::1]` seulement (cas de `ng serve` ou de Vite par défaut), et les WebSockets sont relayés (rechargement automatique des serveurs de dev). Le serveur du projet doit être lancé à part. Nécessite `mod_proxy_http` ; les modules `mod_proxy_balancer`, `mod_slotmem_shm` et `mod_lbmethod_byrequests` (fournis avec XAMPP) sont chargés par le fichier généré.
- **Lien direct** (optionnel) : pour un projet qui tourne ailleurs, par exemple dans Docker en HTTPS (`https://mon-projet.localhost:8443/`). La fiche ouvre ce lien, et Apache redirige `http://<domaine>/` vers lui. Exclusif du port.

Une fois enregistré, la fiche du projet ouvre `http://<domaine>/` dans un nouvel onglet.

### Fonctionnement

- Les vhosts sont stockés dans `manager/vhosts.json` (ignoré par git).
- Le manager génère `apache/conf/extra/httpd-manager-vhosts.conf` et ajoute une fois pour toutes la ligne `IncludeOptional "conf/extra/httpd-manager-vhosts.conf"` à la fin de `httpd-vhosts.conf`.
- Avant d'enregistrer, la conf est vérifiée avec `httpd.exe -t`. Si Apache la refuse, l'ancienne est remise en place et rien n'est modifié.
- Un vhost `localhost` vers `htdocs` est toujours déclaré en premier, pour que http://localhost/ continue d'afficher le manager. Comme il répond à tout nom qu'aucun autre vhost ne déclare, il refuse (403) ceux qui ne sont pas `localhost`, `127.0.0.1` ou `[::1]` : un site malveillant ne peut pas atteindre `htdocs` ou phpMyAdmin en faisant pointer son domaine vers cette machine. Un outil en conteneur qui appelle Apache par `host.docker.internal` doit donc envoyer un en-tête `Host: localhost`.
- Un vhost `manager.localhost` vers le dossier `manager` est toujours déclaré ensuite : c'est l'adresse de la page de configuration. Il ne sert que les quatre fichiers du manager : les alias que XAMPP pose pour tout le serveur (`/phpmyadmin`, `/cgi-bin`, `/licenses`…) y répondent 403.
- **Apache doit être redémarré** pour prendre en compte les changements (XAMPP Control Panel → Apache → Stop puis Start). Un bandeau dit ce qu'il reste à faire : « enregistrez » si la conf générée ne correspond pas à `vhosts.json` (fichier modifié à la main, nouvelle version du manager), « redémarrez Apache » si elle est à jour mais pas encore chargée (elle pose une variable `MANAGER_VHOSTS`, le hash de la conf, que la page compare).
- Un vhost de `vhosts.json` qui ne passe plus les contrôles (dossier web disparu, entrée retouchée…) n'est pas servi, mais sa ligne reste remplie sur la page de configuration, avec la raison. Un projet supprimé ou un `vhosts.json` illisible y sont signalés aussi. Avant qu'un enregistrement n'en perde une partie, une copie datée est gardée (`vhosts.json.<date>.bak`).

### Domaines

- Les domaines en **`.localhost`** pointent automatiquement sur 127.0.0.1 dans Chrome, Edge et Firefox : rien à configurer.
- Pour un autre domaine (ex. `mon-projet.test`), il faut ajouter `127.0.0.1 mon-projet.test` dans `C:\Windows\System32\drivers\etc\hosts` (en administrateur). La page de config affiche la ligne à ajouter si elle manque.

### Sécurité

La page de configuration modifie la conf d'Apache, elle est donc :

- servie sur **sa propre origine**, `manager.localhost`, que rien d'autre ne partage (ni les labs, ni phpMyAdmin) : les labs volontairement vulnérables de `htdocs`, servis sur `localhost`, ne peuvent pas la lire (ni son jeton CSRF), même avec une XSS ;
- servie en HTTP seulement (port 80) : en HTTPS, le vhost de XAMPP sert tout `htdocs` quel que soit le nom demandé, donc les labs partageraient l'origine de la page. Elle y répond 403, comme partout où le vhost `manager.localhost` généré n'a pas posé sa variable `MANAGER_ORIGIN` ;
- accessible uniquement depuis la machine (`127.0.0.1` / `::1`, `Require local`) et via son nom (protection contre le DNS rebinding) ;
- protégée par un jeton CSRF, une session dédiée (`MANAGER_SESSID`, `HttpOnly`, `SameSite=Strict`) et un contrôle de `Origin` / `Sec-Fetch-Site` sur l'envoi du formulaire ;
- envoyée avec une `Content-Security-Policy` stricte, `X-Frame-Options: DENY` et `X-Content-Type-Options: nosniff` ;
- limitée aux dossiers existants de `htdocs`, avec des noms de domaine et des dossiers web validés.

Le dossier `manager` ne sert sur le web que ses pages et leurs ressources : son `.htaccess` n'autorise que `index.php`, `config.php`, `style.css` et `favicon.svg`. Tout autre fichier est refusé d'office, comme `vhosts.json` (projets, domaines, ports internes) ou une copie oubliée. `tests/` a le sien.

La conf générée ferme aussi `/server-info` et `/server-status` (ouverts par `httpd-info.conf` de XAMPP) sur tous les vhosts : ils montrent la conf chargée et les requêtes en cours à toute page de `localhost`, donc aux labs.

À l'installation, tant qu'Apache n'a pas chargé `manager.localhost`, la page reste ouverte sur `http://localhost/manager/config.php` jusqu'au premier enregistrement : enregistrez, redémarrez Apache, puis ouvrez http://manager.localhost/config.php.

## Comment c'est calculé

### Techno prédominante

1. Les fichiers marqueurs sont prioritaires, dans cet ordre (le premier trouvé l'emporte). Pour un projet mixte, le langage serveur passe donc avant le framework JS :

   | Marqueur | Techno |
   | --- | --- |
   | `wp-config.php` ou `wp-content/` | WordPress |
   | `src-tauri/Cargo.toml` ou `src-tauri/tauri.conf.json` | Tauri |
   | `go.mod` | Go |
   | `Cargo.toml` | Rust |
   | `composer.json` | Laravel, Symfony ou PHP |
   | `pom.xml` / `build.gradle` | Java |
   | `requirements.txt` / `pyproject.toml` | Python |
   | `package.json` | Angular, Electron, Next.js, Nuxt, NestJS, Svelte, React, Vue.js ou Express selon les dépendances |
   | `manifest.json` avec `manifest_version` | Extension Chrome |

   Un `package.json` sans framework connu peut n'être que de l'outillage : si les fichiers d'un autre langage sont au moins deux fois plus nombreux que les fichiers JavaScript, c'est ce langage qui l'emporte, sinon TypeScript ou Node.js.

2. Sinon, c'est l'extension de fichier la plus fréquente qui l'emporte (`.php`, `.js`, `.py`, `.html`/`.css`, `.ps1`…). Le Markdown ne compte que s'il n'y a rien d'autre.
3. Aucun fichier reconnu : « Inconnu ».

Le scan ne suit pas les liens symboliques ni les jonctions NTFS : ils peuvent mener hors du projet, voire boucler.

### Date de dernière modification

C'est la date du fichier le plus récent du dossier (et non celle du dossier lui-même).

### Versions

- **XAMPP** : `base_stack_version` dans `C:\xampp\properties.ini` ;
- **PHP** : version du PHP qui sert la page (`PHP_VERSION`) ;
- **MySQL / MariaDB** : sortie de `mysql\bin\mysqld.exe --version` (fonctionne même si le serveur MySQL est arrêté).

### Limites du scan

- Les dossiers `node_modules`, `vendor`, `.git`, `dist`, `build`, `target`, `venv`, `__pycache__`… sont ignorés.
- Le scan s'arrête à 4000 fichiers par projet (`MAX_FILES`).

## Cache

Le scan complet peut prendre plusieurs dizaines de secondes sous Windows. Le résultat est donc gardé dans le dossier temporaire du système (`htdocs-manager-cache.json`), avec les versions et la durée de l'analyse (totale et par projet, en millisecondes). La page affiche toujours ce résultat tout de suite, quel que soit son âge : l'en-tête dit quand il a été calculé et en combien de temps.

- S'il a plus de 10 minutes (`CACHE_TTL`), la page demande une nouvelle analyse après s'être affichée, puis remplace les fiches sur place, sans toucher à la recherche en cours.
- À chaque affichage, un dossier supprimé de `htdocs` disparaît de la liste, et un nouveau dossier est analysé aussitôt.
- Une seule analyse tourne à la fois (verrou `htdocs-manager-cache.json.lock`).
- Seule la toute première visite attend la fin de l'analyse.

Pour forcer une nouvelle analyse, cliquer sur **rafraîchir** en haut de page. Ce bouton envoie un formulaire (POST) accepté seulement depuis `http://localhost` : un autre site ne peut pas lancer l'analyse. Une page d'un lab, servie sur la même origine, le peut ; le verrou et le délai de 10 secondes entre deux analyses (`REFRESH_COOLDOWN`) l'empêchent de les empiler.

La liste des projets n'est servie qu'à cette machine, via `localhost`, `127.0.0.1` ou `[::1]` : un autre nom d'hôte reçoit une erreur 403 (protection contre le DNS rebinding). Elle est envoyée avec une `Content-Security-Policy`, `X-Frame-Options: DENY` et `nosniff`.

## Fichiers

| Fichier | Rôle |
| --- | --- |
| `manager/index.php` | La liste des projets |
| `manager/config.php` | La configuration des vhosts |
| `manager/vhosts.php` | Fonctions partagées (liste des projets, génération et vérification des vhosts, formulaire de config) |
| `manager/scan.php` | Analyse des projets pour la liste (techno, dernière modification, versions) |
| `manager/style.css` | Styles communs aux deux pages |
| `manager/favicon.svg` | L'icône (table de mixage) |
| `manager/vhosts.json` | Vhosts configurés (local, non versionné) |
| `apache/conf/extra/httpd-manager-vhosts.conf` | Conf Apache générée |
| `htdocs/index.php` | Inclut le manager à la racine |
| `htdocs/index.php.bak` | Ancien `index.php` (redirection vers `/dashboard/`) |

## Configuration

Les constantes en haut de `manager/scan.php` :

- `MAX_FILES` : nombre max de fichiers analysés par projet ;
- `IGNORED_DIRS` : dossiers exclus du scan ;
- `EXT_TECH` : correspondance extension → techno.

Et en haut de `manager/index.php` :

- `CACHE_TTL` : âge du cache, en secondes, à partir duquel l'analyse est refaite en arrière-plan ;
- `TECH_COLORS` : couleur du badge pour chaque techno.

## Développement

La CI (GitHub Actions) vérifie chaque PR : secrets (Gitleaks), syntaxe PHP 8.2, PHPStan, Semgrep, format (PHP-CS-Fixer) et tests.

- Tests : `C:\xampp\php\php.exe tests/run.php`. Dans la CI, l'extension PCOV mesure en plus la couverture : le tableau par fichier (lignes couvertes, pourcentage) s'affiche à la fin des tests et dans le résumé du job Tests. Le job échoue sous 85 % au total, sous 80 % pour un fichier, ou si un fichier PHP du dossier n'est chargé par aucun test (`COVERAGE_MIN_TOTAL` et `COVERAGE_MIN_FILE` dans `tests/coverage.php`). Les tests couvrent `vhosts.php`, `scan.php` (sur des projets factices) et les deux pages : `index.php` et `config.php` sont lancés comme une requête dans un processus PHP à part (`tests/page-prepend.php`), avec un htdocs, une conf Apache et une session temporaires ; le vrai htdocs et la vraie conf ne sont jamais touchés. Sans PCOV (XAMPP), les tests tournent sans mesure.
- Format : le code suit la norme PER-CS (`.php-cs-fixer.dist.php`). Avec [PHP-CS-Fixer](https://github.com/PHP-CS-Fixer/PHP-CS-Fixer/releases) (le `.phar`, de la même version que la CI) :

  ```bash
  C:\xampp\php\php.exe php-cs-fixer.phar fix --dry-run --diff   # voir les écarts
  C:\xampp\php\php.exe php-cs-fixer.phar fix                    # les corriger
  ```

- Les fichiers PHP restent en LF, même sous Windows (`.gitattributes`) : leurs chaînes multilignes finissent dans la conf Apache.
- Le commit de formatage initial est ignoré par `git blame` avec `git config blame.ignoreRevsFile .git-blame-ignore-revs`.

## Revenir au dashboard XAMPP

Remettre l'ancien fichier en place :

```bash
cp /c/xampp/htdocs/index.php.bak /c/xampp/htdocs/index.php
```
