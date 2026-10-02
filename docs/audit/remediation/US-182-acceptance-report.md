# US-182 — Procès-verbal de recette finale

Recette exécutée le 01/10/2026 par le développement sur la pile Docker de
référence, au commit `b76100f915f832eeab89d3f68082133192d7529b`. Journal
complet : [US-182-acceptance-log.txt](US-182-acceptance-log.txt). État de
chaque point : [CHECKLIST.md](CHECKLIST.md).

**Ce procès-verbal n'est pas signé.** La validation appartient à
l'acquéreur, qui rejoue les contrôles ci-dessous sur son propre
environnement de recette avant de signer. Chaque ligne donne la commande
ou l'adresse à utiliser.

## 1. Environnement

| Élément | Valeur |
| --- | --- |
| Pile | `docker compose up -d --build`, fichier de recette avec phpMyAdmin ; en production, `-f docker-compose.yml` seul |
| Commit | `b76100f`, inscrit dans l'image par `BUILD_SHA`, lu dans le conteneur |
| Environnement | `ENVIRONMENT=prod`, `DB_DRIVER=mysql`, MySQL 8.0.46, utf8mb4, 78 tables |
| Processus 1 du conteneur | `supervisord`, utilisateur 33 : aucun processus root |
| Démarrage | pile saine en 79 s après reconstruction |

## 2. Contrôles exécutés

| N° checklist | Contrôle | Commande ou adresse | Résultat |
| --- | --- | --- | --- |
| 8, 24 | Santé | `GET /health/live`, `/health/ready`, `/health` | 200, tous les composants à `true` |
| 8 | Version réservée aux administrateurs | `GET /health/version` sans session | 404 |
| 7 | En-têtes de sécurité | `curl -D - http://127.0.0.1:8000/` | CSP, Permissions-Policy, Referrer-Policy, nosniff, X-Frame-Options présents |
| 7 | HSTS | idem, en HTTPS ou derrière le proxy déclaré dans `TRUSTED_PROXY_IPS` | non émis en HTTP, c'est voulu ; comportement couvert par `SecurityHeadersMiddlewareTest` ; **à vérifier derrière le proxy TLS de l'acquéreur** |
| 6 | Fichiers téléversés jamais exécutés | fichier `.php` et `.svg` déposés dans `public/uploads`, puis `GET /uploads/...` | 403 et 403 |
| 16 | Base de production | `SELECT VERSION()` ; `migrations:up-to-date` | MySQL 8.0.46 ; aucune migration en attente |
| 4, 5 | Journal d'audit chaîné | `app:security:verify-audit-log` | **échec sur cette recette**, voir paragraphe 3 |
| 18 | Tâches planifiées | `option.cron.last_run` | dernière exécution il y a 48 s |
| 20 | Sauvegarde | `scripts/backup/backup.sh` avec une configuration temporaire | jeu chiffré produit en 12 s, dump vérifié dans une base temporaire |
| 20 | Surveillance des sauvegardes | `scripts/backup/check.sh` | jeu complet, 0 heure |
| 2 | Secrets dans l'historique | `gitleaks git --log-opts=--all` | 40 Mo scannés, aucune fuite |
| 11 | SBOM | `node scripts/generate-sbom.mjs`, deux fois | valide, identique à l'octet |
| 14 | Licences | `node scripts/license-inventory.mjs --check` | 449 paquets, aucun non examiné |
| 9, 10 | Chaîne d'approvisionnement | `node scripts/verify-supply-chain.mjs` | pass |
| 1, 3, 26, 27, 29 | CI du commit | https://github.com/lagenceX/portia/actions/runs/36856176066 | 9 jobs réussis : tests, couverture 41 %, MySQL, S3, front, audit des dépendances, Trivy, Semgrep, secrets |
| 22 | Restauration sur environnement vierge | exécutée le 30/09, pas rejouée ici | identique à la sauvegarde, [US-084-restoration-test-log.txt](US-084-restoration-test-log.txt) |

Contrôles non rejoués ici parce qu'ils sont des documents ou des décisions :
points 12, 13, 15, 17, 19, 21, 23, 25, 28, 30 à 44 ; leur état est dans
[CHECKLIST.md](CHECKLIST.md).

## 3. Réserves

| Réserve | Détail | Conséquence pour la signature |
| --- | --- | --- |
| Journal d'audit de la recette invérifiable | le trousseau d'audit de cette recette a été régénéré le 28/09 sous le même numéro de version, après la première entrée du 25/09 ; sur une pile neuve, la vérification réussit, 37 entrées le 30/09 | l'acquéreur rejoue le contrôle sur son environnement, créé avec un trousseau unique |
| HSTS non observé | la recette est en HTTP sans proxy de confiance | à observer derrière le proxy TLS de l'acquéreur |
| Rejeu par un tiers | tous les contrôles ont été exécutés par le développement | la recette de l'acquéreur est ce rejeu |
| Test d'intrusion | non réalisé, US-180 | la signature peut en faire une condition |
| Points en attente | 8 pièces du vendeur, 7 décisions, 1 action de l'acquéreur, voir CHECKLIST.md | à lister dans le procès-verbal signé comme réserves ou comme conditions |

## 4. Constats hors checklist, documentés et non corrigés

Relevés pendant la remédiation ; ils ne font pas partie du plan mais
l'acquéreur doit les connaître avant de signer. Détail dans
[MODULES.md](../../developer/MODULES.md), paragraphe 12, et
[US-180-pentest-scope.md](US-180-pentest-scope.md), paragraphe 4.

| Constat | Gravité estimée |
| --- | --- |
| Un abonnement impayé continue de recevoir ses crédits | élevée, revenu |
| Crédits d'un espace modifiés sans verrou | élevée, soldes |
| Un écouteur en échec arrête toutes les tâches planifiées suivantes | élevée, exploitation |
| Fichiers d'une présentation partagée servis sans le mot de passe ; déverrouillage sans limite d'essais | élevée, confidentialité |
| Deux routes de téléchargement sans contrôle de propriétaire | élevée, confidentialité |
| Courriels perdus en silence quand le serveur SMTP échoue | élevée, exploitation |
| Module Publication non activé, routes en erreur 500 | moyenne |
| Effacement de compte par découverte du schéma | moyenne, à surveiller |

## 5. Signatures

| | Nom et qualité | Date | Signature |
| --- | --- | --- | --- |
| Recette rejouée par l'acquéreur le : | | | |
| Réserves acceptées, listées ci-dessus : | | | |
| Validation de l'acquéreur : | | | |
