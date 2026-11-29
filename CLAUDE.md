@~/.claude/facon-de-travailler.md

# Manager (htdocs manager)

Page d'accueil de XAMPP (liste des projets de `htdocs`) et gestionnaire de vhosts Apache.
Le fonctionnement est décrit dans `README.md`.

## Tickets et dépôt

- Tableau Todoom : **Manager** (préfixe `MAN`). Lis son contexte avec `get_board` avant chaque ticket.
- Dépôt : GitHub `mehdiAberkane/manager-xampp`, branche principale `main`.
- L'identité git de ce dépôt est configurée en local (`mehdiAberkane`, adresse noreply GitHub) :
  ne la change pas, et n'utilise jamais l'adresse email réelle de l'utilisateur.

## Exceptions à la façon de travailler

- **Pas de CI** sur le dépôt : la fusion automatique ne peut pas se déclencher. Ouvre la PR
  et laisse l'utilisateur la fusionner.
- **`gh` n'est pas dans le PATH** des outils Bash et PowerShell : appelle-le par son chemin,
  `"/c/Program Files/GitHub CLI/gh.exe"` (déjà connecté au compte `mehdiAberkane`), pour ouvrir
  la PR, puis note son URL sur la carte. Il ajoute des lignes d'aide (`gh event listen`…) à sa
  sortie : relis le numéro de la PR avec `gh pr list` plutôt que de le déduire de cette sortie.
- **Pas de tests unitaires** pour l'instant : les vérifications sont celles ci-dessous.
  Si un ticket ajoute de la logique testable, propose d'abord un outillage (PHPUnit)
  plutôt que de l'installer sans le demander.

## Vérifications avant « A verifier »

- `C:\xampp\php\php.exe -l` sur chaque fichier PHP modifié.
- `C:\xampp\apache\bin\httpd.exe -t` (lancé depuis PHP, retire les variables `AP_*`
  de l'environnement : voir `testApacheConfig()`).
- Le rendu dans le navigateur intégré : http://localhost/ et http://manager.localhost/config.php
  (la page de config est sur sa propre origine, voir README « Sécurité »).
- Un changement de conf Apache ne s'applique qu'au **redémarrage d'Apache**, que
  l'utilisateur fait depuis le XAMPP Control Panel : demande-le, ne redémarre pas Apache toi-même.

## Pièges connus

- Apache n'écoute **qu'en local** (`127.0.0.1` / `[::1]`, ports 80 et 443). Ne réexpose jamais
  rien sur le réseau : les labs volontairement vulnérables de `htdocs` deviendraient joignables.
- Garde les vhosts générés en `<VirtualHost *:80>` : un vhost lié à une IP précise ferait passer
  au second plan les vhosts déclarés à la main en `*:80` dans `httpd-vhosts.conf`.
- `vhosts.json` contient les noms des projets : il est ignoré par git, ne le commite jamais.
  Pas de noms de projets ou de clients dans le code, le README ou les commits.
- Fins de ligne de la conf Apache : `httpd.conf` est en LF, `extra/httpd-ssl.conf` en CRLF.
  `sed -i` peut les changer : compare avec `diff` avant de valider.
- Les outils d'édition avalent les antislashs (`\\` dans un heredoc, `\uXXXX` dans Write/Edit) :
  relis les octets écrits dans une regex ou un chemin Windows.
- Le label « git » des fiches est calculé à chaque affichage, **hors cache**, à la demande de
  l'utilisateur : ne le déplace pas dans le cache.
