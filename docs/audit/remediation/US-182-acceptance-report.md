# US-182 — Procès-verbal de recette finale

**Statut : à refaire sur la version fusionnée.** La recette et la CI citées ici portent sur le commit `50c6c30` de la branche du lot 2, qui n'est pas la version finale : la version de référence pour le test d'intrusion est la version fusionnée (branche `fusion/v51`), à figer une fois sa CI verte. Voir [FUSION-V51.md](FUSION-V51.md). La CI a échoué au commit suivant l'exécution citée (`618975e`, exécution 37774283635, job MySQL) sur un test instable des tâches planifiées, corrigé ensuite par `0e0c181` (exécution 37799074804, verte). La recette est à rejouer sur la version fusionnée.

Recette exécutée le 01/10/2026 au commit `b76100f`, puis **rejouée en
entier le 08/10/2026** par le développement sur la pile Docker de
référence, au commit final du lot 2
`50c6c308b1ccf86a0f8ff1305023fea42839c911` (C2-51). Les valeurs ci-dessous sont
celles du rejeu. Journal complet, les deux exécutions :
[US-182-acceptance-log.txt](US-182-acceptance-log.txt). État de
chaque point : [CHECKLIST.md](CHECKLIST.md).

**Ce procès-verbal n'est pas signé.** La validation appartient à
l'acquéreur, qui rejoue les contrôles ci-dessous sur son propre
environnement de recette avant de signer. Chaque ligne donne la commande
ou l'adresse à utiliser.

## 1. Environnement

| Élément | Valeur |
| --- | --- |
| Pile | `docker compose up -d --build`, fichier de recette avec phpMyAdmin ; en production, `-f docker-compose.yml` seul |
| Commit | `50c6c30`, inscrit dans l'image par `BUILD_SHA`, lu dans le conteneur |
| Environnement | `ENVIRONMENT=prod`, `DB_DRIVER=mysql`, MySQL 8.0.46 (exécuté sur 8.0 ; à rejouer sur 8.4), utf8mb4, 79 tables |
| Processus 1 du conteneur | `supervisord`, utilisateur 33 : aucun processus root |
| Démarrage | pile saine en 26 s après reconstruction ; premier démarrage en une commande prouvé par le job CI `docker-stack` (C2-21) |

## 2. Contrôles exécutés

| N° checklist | Contrôle | Commande ou adresse | Résultat |
| --- | --- | --- | --- |
| 8, 24 | Santé | `GET /health/live`, `/health/ready`, `/health` | 200, tous les composants à `true` |
| 8 | Version réservée aux administrateurs | `GET /health/version` sans session | 404 |
| 7 | En-têtes de sécurité | `curl -D - http://127.0.0.1:8000/` | CSP, Permissions-Policy, Referrer-Policy, nosniff, X-Frame-Options présents |
| 7 | HSTS | idem, en HTTPS ou derrière le proxy déclaré dans `TRUSTED_PROXY_IPS` | non émis en HTTP, c'est voulu ; émis par nginx sur chaque réponse HTTPS depuis C2-17, couvert par `PublicUploadHardeningTest` et `SecurityHeadersMiddlewareTest` ; **à vérifier derrière le proxy TLS de l'acquéreur** |
| 6 | Fichiers téléversés jamais exécutés | fichier `.php` et `.svg` déposés dans `public/uploads`, puis `GET /uploads/...` | 403 et 403 |
| 16 | Base de production | `SELECT VERSION()` ; `migrations:up-to-date` | MySQL 8.0.46 (exécuté sur 8.0 ; à rejouer sur 8.4) ; aucune migration en attente |
| 4, 5 | Journal d'audit chaîné | `app:security:verify-audit-log` | **échec sur cette recette**, voir paragraphe 3 |
| 18 | Tâches planifiées | `option.cron.last_run` | dernière exécution il y a 81 s |
| 20 | Sauvegarde | `scripts/backup/backup.sh` avec une configuration temporaire | jeu chiffré produit en 21 s, dump chiffré à la volée puis rechargé dans une base temporaire (C2-08), 79 tables, 165 lignes |
| 20 | Surveillance des sauvegardes | `scripts/backup/check.sh` | jeu complet, 0 heure |
| 2 | Secrets dans l'historique | `gitleaks git --log-opts=--all` | 41 Mo scannés, aucune fuite |
| 11 | SBOM | `node scripts/generate-sbom.mjs`, deux fois | valide, identique à l'octet |
| 14 | Licences | `node scripts/license-inventory.mjs --check` | 433 paquets, aucun non examiné |
| 9, 10 | Chaîne d'approvisionnement | `node scripts/verify-supply-chain.mjs` | pass |
| 1, 3, 26, 27, 29 | CI du commit | https://github.com/lagenceX/portia/actions/runs/37763876809 | 10 jobs réussis sur la CI de la branche du lot 2 (la CI fusionnée en compte 9, sans S3 ni pile Docker ; échec au commit suivant, voir le statut en tête) : tests (2 120), couverture 42 %, MySQL, S3, front, audit des dépendances, Trivy, Semgrep, secrets, pile Docker |
| 22 | Restauration sur environnement vierge | job CI `docker-stack` de ce commit : sauvegarde, base détruite, restauration (C2-09) ; essai manuel du 30/09 | « identical to the backup », administrateur reconnecté ; [US-084-restoration-test.md](US-084-restoration-test.md), [US-005-docker-startup.txt](US-005-docker-startup.txt) |

Contrôles non rejoués ici parce qu'ils sont des documents ou des décisions :
points 12, 13, 15, 17, 19, 21, 23, 25, 28, 30 à 44 ; leur état est dans
[CHECKLIST.md](CHECKLIST.md).

## 3. Réserves

| Réserve | Détail | Conséquence pour la signature |
| --- | --- | --- |
| Journal d'audit de la recette invérifiable | le trousseau d'audit de cette recette a été régénéré le 28/09 sous le même numéro de version, après la première entrée du 25/09 ; même constat au rejeu du 08/10 ; sur une pile neuve, la vérification réussit (30/09, et pile jetable de la CI) | l'acquéreur rejoue le contrôle sur son environnement, créé avec un trousseau unique |
| HSTS non observé | la recette est en HTTP sans proxy de confiance | à observer derrière le proxy TLS de l'acquéreur |
| Rejeu par un tiers | tous les contrôles ont été exécutés par le développement | la recette de l'acquéreur est ce rejeu |
| Test d'intrusion | non réalisé, US-180 | la signature peut en faire une condition |
| Points en attente | 8 pièces du vendeur, 7 décisions dont les avis Debian sans correctif (C2-11), 1 action de l'acquéreur, voir CHECKLIST.md | à lister dans le procès-verbal signé comme réserves ou comme conditions |

## 4. Constats hors checklist relevés pendant la remédiation

Relevés pendant la remédiation et consignés dans
[MODULES.md](../../developer/MODULES.md), paragraphe 12, et
[US-180-pentest-scope.md](US-180-pentest-scope.md), paragraphe 4. Ils
ont été repris dans le lot 2 (aucune décision du propriétaire n'est tracée) : chacun est corrigé
par un commit dédié, avec un test, sur ce commit final.

| Constat | Gravité estimée | Correction |
| --- | --- | --- |
| Un abonnement impayé continue de recevoir ses crédits | élevée, revenu | C2-30 |
| Crédits d'un espace modifiés sans verrou | élevée, soldes | C2-31 |
| Un écouteur en échec arrête toutes les tâches planifiées suivantes | élevée, exploitation | C2-36 |
| Fichiers d'une présentation partagée servis sans le mot de passe ; déverrouillage sans limite d'essais | élevée, confidentialité | C2-33 |
| Deux routes de téléchargement sans contrôle de propriétaire | élevée, confidentialité | C2-32 |
| Courriels perdus en silence quand le serveur SMTP échoue | élevée, exploitation | C2-37 |
| Module Publication non activé, routes en erreur 500 | moyenne | C2-38, routes retirées |
| Effacement de compte par découverte du schéma | moyenne, à surveiller | C2-39 |

## 5. Signatures

| | Nom et qualité | Date | Signature |
| --- | --- | --- | --- |
| Recette rejouée par l'acquéreur le : | | | |
| Réserves acceptées, listées ci-dessus : | | | |
| Validation de l'acquéreur : | | | |
