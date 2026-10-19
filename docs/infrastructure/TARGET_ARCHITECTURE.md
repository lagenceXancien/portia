# Architecture cible de production

Composants de la production visée, nature de chacun, et ce qu'il faut pour
faire tourner plusieurs instances de l'application (US-089, US-090). Les
constats viennent d'une lecture du code et d'essais du 30/09/2026 ; les
preuves sont dans le
[dossier de remédiation](../audit/remediation/US-090-multi-instance.md).

Documents liés : [haute disponibilité](HIGH_AVAILABILITY.md),
[plan de reprise](DISASTER_RECOVERY.md), [sauvegardes](BACKUP.md),
[stockage objet](STORAGE.md), [base de données](DATABASE.md),
[déploiement](DEPLOYMENT.md).

L'hébergeur, l'outil d'infrastructure et le niveau de disponibilité ne sont
pas décidés (US-054, US-070, US-086, US-092). Ce document décrit une cible
indépendante du fournisseur et ce que chaque palier demande.

## 1. Schéma

```text
                          Internet
                              |
                    +---------+---------+
                    |  Répartiteur TLS  |   certificat, HTTPS, en-têtes
                    |  (reverse proxy)  |   X-Forwarded-For de confiance
                    +----+---------+----+
                         |         |
              +----------+--+   +--+----------+
              | Instance 1  |   | Instance N  |   image Docker identique,
              | nginx 8080  |   | nginx 8080  |   même commit, mêmes secrets
              | php-fpm     |   | php-fpm     |
              | boucle cron |   | boucle cron |   une seule exécute les
              +--+---+---+--+   +--+---+---+--+   tâches, par verrou en base
                 |   |   |         |   |   |
        +--------+   |   +----+----+   |   +-----------+
        |            |        |        |               |
  +-----+------+  +--+--------+--+  +--+-----------+   |
  |   MySQL    |  | Bucket S3    |  | Gestionnaire |   |
  |   8.4      |  | privé        |  | de secrets   |   |
  | (état)     |  | (fichiers)   |  +--------------+   |
  +-----+------+  +------+-------+                     |
        |                |              +--------------+--------------+
        |  sauvegarde    | versions     | Services externes           |
  +-----+----------------+-------+      | fournisseurs IA, paiement,  |
  | Bucket de sauvegarde         |      | courriel, OAuth             |
  | autre compte, autre site     |      +-----------------------------+
  +------------------------------+
```

Aujourd'hui, la recette est le cas N = 1 : une instance, MySQL dans le même
fichier Compose, fichiers sur le disque du serveur.

## 2. Composants avec et sans état

| Composant | État | Où vit l'état | Partagé entre instances |
| --- | --- | --- | --- |
| Application PHP, nginx et php-fpm | sans état pour les requêtes | | sans objet |
| Sessions | sans état côté serveur | jeton JWT signé dans un cookie ; révocation par `user.session_version` en base | oui, si `JWT_TOKEN` est identique partout |
| Jeton CSRF | sans état | double envoi, empreinte dans le JWT | oui |
| Transactions OAuth, présence, limites de débit d'authentification | avec état | base | oui |
| Journal d'audit de sécurité | avec état | base, chaîné sous verrou | oui |
| Réglages de l'administration (options) | avec état | base, relus à chaque requête | oui |
| Base de données | avec état | MySQL | oui |
| Fichiers des utilisateurs | avec état | disque local ou bucket S3 | **seulement avec `STORAGE_DRIVER=s3`** |
| Embeddings | avec état | `var/private/embeddings` ou bucket | **seulement avec `STORAGE_DRIVER=s3`** |
| Cache applicatif | avec état, reconstructible | `var/cache` de chaque instance | **non** |
| Journaux applicatifs | avec état | `var/log` de chaque instance | **non** |
| Tâches planifiées | sans état propre | boucle dans chaque conteneur, verrou en base | oui depuis US-090 |
| Registre des modèles IA | avec état | `config/registry/registry.json` dans l'image | **non** |
| Extensions et thèmes installés | avec état | `extra/`, `vendor/`, `composer.json` dans l'image ; l'installateur de l'administration, qui garde `unzip` et Composer dans l'image, n'écrit que sur l'instance qui l'exécute | **non** |
| Secrets | avec état | `.env` aujourd'hui | à centraliser |

## 3. Ce qui fonctionne déjà avec plusieurs instances

Vérifié dans le code :

| Sujet | Mécanisme |
| --- | --- |
| Connexion, déconnexion, révocation | JWT sans état, version de session en base |
| Limites de débit de connexion et de récupération de mot de passe | table `security_rate_limit`, incrément atomique |
| Webhooks des fournisseurs IA | déduplication en base sous verrou de ligne |
| État des générations, flux SSE | en base ; un flux tient dans une seule requête |
| Réservations de crédits | transition conditionnelle en base |
| Effacement de données personnelles | réservation par bail en base |
| Fichiers, avec `STORAGE_DRIVER=s3` | bucket commun, contrôle d'accès par l'application |
| Tâches planifiées | une instance à la fois, une exécution par minute (paragraphe 4) |

## 4. Tâches planifiées : une seule exécution

Chaque conteneur lance sa boucle (`docker/cron-runner.sh`) toutes les
minutes. Avant US-090, N instances exécutaient donc N fois chaque tâche.
Plusieurs tâches n'ont pas de protection propre : renouvellement des
abonnements, libération des générations en échec, veille web facturée par
un fournisseur, courriel quotidien, import.

`cron.php` demande désormais l'exécution à la base (`CronRunGuard`) :

| Règle | Mécanisme |
| --- | --- |
| Une instance à la fois | verrou nommé MySQL `GET_LOCK('avatawork-cron', 0)` |
| Une exécution par minute pour l'ensemble | refus si la dernière exécution date de moins de 45 s |
| Reprise si l'instance tombe | le verrou appartient à la session de base : il tombe avec elle, l'instance suivante prend le relais à son tour de boucle |
| Aucun réglage | chaque instance garde sa boucle ; aucune n'est désignée |
| SQLite | une seule machine : l'exécution est toujours accordée |

Mesure avec trois instances sur la même base, 175 s :

| | Exécutions des tâches |
| --- | --- |
| Avant | 9 |
| Après | 3 |

## 5. Prérequis pour plusieurs instances

### Infrastructure

| Prérequis | État | Détail |
| --- | --- | --- |
| Répartiteur de charge avec TLS | à fournir | contrôle de santé sur `/health/ready` ; aucune affinité de session nécessaire |
| Adresse du client | réglage | `TRUSTED_PROXY_IPS` doit lister le répartiteur, sinon toutes les limites par adresse portent sur la sienne |
| Stockage objet partagé | prêt | `STORAGE_DRIVER=s3` et migration des fichiers, voir STORAGE.md ; fournisseur à choisir (US-070) |
| Base managée avec réplication | à fournir | MySQL 8.4 (8.4.10) ; le verrou des tâches exige que toutes les instances parlent au même primaire |
| Secrets centralisés | à fournir | `JWT_TOKEN`, `BYOK_KEK_KEYRING`, `AUDIT_LOG_HMAC_KEYS` et les identifiants S3 identiques sur toutes les instances, servis par un gestionnaire de secrets |
| Journaux centralisés | à fournir | l'application écrit dans `var/log` ; seuls nginx, php-fpm et la boucle cron écrivent sur la sortie standard |
| Migrations de schéma | réglage | `RUN_MIGRATIONS=false` sur les instances ; les migrations sont lancées une fois, par le déploiement |
| Nom de conteneur | à modifier | `container_name: avatawork_app` dans `docker-compose.yml` interdit deux répliques dans un même projet Compose |

### Application : écarts à traiter avant d'ajouter une instance

| Écart | Conséquence avec N instances | Traitement proposé |
| --- | --- | --- |
| Cache sur le disque de chaque instance | « Vider le cache » de l'administration n'agit que sur une instance ; statistiques différentes pendant 1 à 5 minutes | cache partagé, ou vidage au déploiement |
| Limite de débit des commentaires publics de présentation dans le cache local | limite multipliée par N ; un courriel par instance pendant le délai de 30 s | passer par `PersistentRateLimiter`, déjà en base |
| Journaux dans `var/log` | dispersés par instance | sortie standard, ou collecte des fichiers |
| Registre des modèles dans l'image | un réglage fait sur une instance est inconnu des autres, et perdu au redéploiement | le porter en base ou dans le stockage partagé |
| Extensions, thèmes et mise à jour installés depuis l'administration | écrits dans l'image d'une seule instance, perdus au redéploiement | les intégrer à l'image au moment de la construction |
| Témoin du balayage Luma | avec le stockage objet, le témoin est écrit dans le bucket sous `.storage-check/` : toutes les instances lisent celui de l'instance qui exécute les tâches (C2-20) ; avec le disque local il reste dans `var/private`, ce qui suppose une seule instance | fait pour le stockage objet |
| Migrations au démarrage sans verrou | deux démarrages simultanés appliquent la même migration | migrations lancées par le déploiement, voir ci-dessus |
| Création du premier administrateur au démarrage | le second conteneur échoue une fois puis redémarre | sans conséquence ; à lancer une seule fois avec les migrations |
| Sauvegarde des fichiers locaux | `backup.sh` lit le disque d'une seule instance | sans objet avec `STORAGE_DRIVER=s3` |

Constat fait pendant cet inventaire, valable dès une seule instance : dans
l'image Docker, l'utilisateur web ne peut écrire ni dans `extra/`, ni dans
`config/registry`, ni dans `vendor/`. L'installation d'une extension et la
modification du registre des modèles depuis l'administration ne peuvent
donc pas aboutir dans le conteneur. À traiter comme une story à part.

## 6. Paliers

| Palier | Contenu | Dépend de |
| --- | --- | --- |
| 1. Une instance durcie | état actuel, avec sauvegardes hors site et stockage objet | US-070, US-086 |
| 2. Plusieurs instances, un site | répartiteur, base managée, secrets et journaux centralisés, écarts du paragraphe 5 traités | décision US-092 |
| 3. Plusieurs zones | base répliquée entre zones, bascule automatique | décision US-092, coût significatif |

Le passage au palier 2 ou 3 est une décision de l'acquéreur : voir la
[note US-092](../audit/remediation/US-092-high-availability-decision.md).
