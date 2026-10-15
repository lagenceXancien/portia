# US-053 — Procédure de déploiement écrite et testée

Date : 2026-09-29. Procédure :
[docs/infrastructure/DEPLOYMENT.md](../../infrastructure/DEPLOYMENT.md).
Journal du rejeu : [US-053-deployment-log.txt](US-053-deployment-log.txt).

## État des critères de la fiche

| Critère | État |
| --- | --- |
| Étapes : dépendances, build frontend, configuration de la base, migrations, démarrage, vérification `/health` | Fait |
| Capture ou log de démarrage réussi | Fait |
| Procédure rejouée par une personne autre que l'auteur | **À faire** : fiche de rejeu ci-dessous |

Le rejeu décrit ici a été fait par l'auteur de la procédure, depuis un
répertoire neuf et des volumes vides. Il prouve que la procédure fonctionne.
Il ne remplace pas le rejeu par un tiers que la fiche demande.

## Ce qui a été livré

- `docs/infrastructure/DEPLOYMENT.md` : première installation, vérification,
  mise à jour, retour arrière, déploiement sans Docker, refus de démarrage.
- Identité de la version : l'image reçoit le commit par l'argument de
  construction `BUILD_SHA` (`Dockerfile`, `docker-compose.yml`, job CI). Ce
  point était resté ouvert dans US-050 et US-060.

## Résultats du rejeu

### Avec Docker, configuration de production

| Étape | Résultat |
| --- | --- |
| Configuration | `.env` créé depuis le modèle, 7 secrets générés |
| Construction | code de sortie 0, 32 s avec les couches en cache |
| Démarrage | réseau et trois volumes créés, base saine puis application démarrée |
| Migrations | 91 migrations, 467 requêtes SQL, 28 s |
| Administrateur | `Administrator admin@example.test created.` |
| État sain | 74 s après la commande de démarrage |
| `/health/live`, `/health/ready`, `/health` | 200, tous les composants à `true` |
| Connexion de l'administrateur | 200, `is_admin: true` |
| `/health/version` sans session | 404 |
| `/health/version` avec la session administrateur | 200, `sha` égal au commit déployé |
| Processus | `supervisord`, `php-fpm`, `nginx` et cron démarrés sous l'utilisateur 33 |

### Mise à jour et retour arrière

| Opération | Résultat |
| --- | --- |
| Mise à jour vers une autre version | conteneur applicatif recréé, base non touchée, sain en 16 s |
| Données après mise à jour | connexion de l'administrateur 200, `Already at the latest version`, compte inchangé |
| Version affichée | le nouveau `sha` |
| Retour à la version précédente | sain en 13 s, connexion 200, `sha` d'origine |
| Sauvegarde avant mise à jour | commande `mysqldump` de la procédure exécutée sur la recette, code de sortie 0 |

### Sans Docker

| Étape | Résultat |
| --- | --- |
| `composer install --no-dev` | 132 paquets, 18 s |
| `npm ci` | 203 paquets, 12 s |
| `npm run build` | 6 s, manifest présent |
| Base et compte dédié | créés avec les dix privilèges documentés |
| Migrations | 91 migrations, 31 s |
| `php scripts/create_admin.php` | administrateur créé |
| `/health/live`, `/health/ready`, `/health` | 200 |
| Connexion et `/health/version` | 200, `sha` égal au commit |

Limite de cet essai : les commandes ont été exécutées dans des conteneurs
PHP 8.2 et Node 24, et l'application servie par le serveur intégré de PHP.
L'essai valide les commandes et leur ordre. Il ne valide pas une
configuration Nginx et PHP-FPM installée à la main ; celle du dépôt est
validée par le chemin Docker.

### Refus vérifiés

| Cas | Résultat |
| --- | --- |
| `DB_PASSWORD` absent | Compose refuse : `required variable DB_PASSWORD is missing a value` |
| Trousseau d'audit vide | le conteneur s'arrête, code de sortie 1, message explicite |

## Fiche de rejeu par un tiers

À remplir par une personne qui n'a pas écrit la procédure, sur une machine
où le projet n'a jamais été installé. Elle suit uniquement
`docs/infrastructure/DEPLOYMENT.md`, paragraphe 3, sans aide de l'auteur.

| Élément | Valeur |
| --- | --- |
| Nom de la personne | |
| Date | |
| Machine et système | |
| Version de Docker (`docker compose version`) | |
| Commit déployé (`git rev-parse HEAD`) | |

| Étape | Réussie | Durée | Remarque |
| --- | --- | --- | --- |
| 1. Code récupéré au commit voulu | | | |
| 2. `.env` créé, secrets générés, variables renseignées | | | |
| 3 à 7. `docker compose -f docker-compose.yml up -d --build` | | | |
| `avatawork_app` et `avatawork_db` en `healthy` | | | |
| `/health/live` répond 200 | | | |
| `/health/ready` répond 200, tous les composants à `true` | | | |
| Connexion avec le compte administrateur | | | |
| `/health/version` affiche le commit déployé | | | |

Questions à noter pendant le rejeu : une étape était-elle ambiguë ? Une
information manquait-elle ? Un message d'erreur était-il incompréhensible ?
Chaque réponse donne lieu à une correction de la procédure.

Joindre le résultat de `docker compose -f docker-compose.yml logs app`,
relu pour vérifier qu'il ne contient aucun secret.
