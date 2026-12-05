# Haute disponibilité

Comportement de l'application en cas de panne, et ce qu'une production
hautement disponible demande (US-091). Ce document distingue ce qui existe
et a été vérifié de ce qui reste à fournir. Il ne fixe aucun niveau de
service : celui-ci découle des objectifs de reprise (US-086) et de la
décision de mise en œuvre (US-092).

Documents liés : [architecture cible](TARGET_ARCHITECTURE.md),
[plan de reprise](DISASTER_RECOVERY.md), [sauvegardes](BACKUP.md),
[base de données](DATABASE.md), [déploiement](DEPLOYMENT.md).

## 1. État actuel

Une instance applicative, une base MySQL, un serveur. Chaque composant est
un point de défaillance unique. La protection actuelle est la restauration,
pas la continuité :

| Panne | Comportement actuel | Durée d'interruption |
| --- | --- | --- |
| Processus nginx, php-fpm ou boucle cron | relancé par supervisord | quelques secondes |
| Conteneur applicatif | relancé par Docker (`restart: unless-stopped`) ; état `unhealthy` visible par `/health/live` | le temps du redémarrage |
| Conteneur MySQL | relancé par Docker ; l'application attend la base | le temps du redémarrage |
| Serveur | aucune bascule ; restauration sur un nouveau serveur | voir BACKUP.md, paragraphe 8, plus la mise à disposition du serveur |
| Disque ou base corrompus | restauration depuis la sauvegarde | idem ; perte limitée à l'intervalle entre deux sauvegardes |

## 2. Bascule de la base

| Sujet | État | À fournir |
| --- | --- | --- |
| Primaire unique | en place | |
| Réplica et bascule automatique | absents | base managée MySQL 8.4 avec réplica dans une autre zone, ou réplication gérée par l'exploitant |
| Adresse de connexion | `DB_HOST` | un nom stable qui suit le primaire après bascule |
| Reconnexion de l'application | une requête en cours échoue ; la suivante ouvre une nouvelle connexion | aucun développement ; à vérifier lors d'un essai de bascule |
| Verrou des tâches planifiées | lié à la session de base | il tombe avec le primaire ; l'exécution reprend au tour de boucle suivant |
| Lectures sur réplica | non utilisées | l'application n'envoie rien aux réplicas ; ils servent à la bascule, pas à la charge |
| Chiffrement de la liaison | absent | recommandation R8 de la note US-059, nécessaire dès que la base quitte le serveur |

Une réplication asynchrone peut perdre les dernières transactions lors
d'une bascule. La perte acceptable est le RPO : à décider (US-086).

## 3. Réplication des fichiers

| Mode | Protection | À fournir |
| --- | --- | --- |
| `STORAGE_DRIVER=local` | sauvegarde chiffrée hors site | rien de plus ; pas de continuité |
| `STORAGE_DRIVER=s3` (reporté après l'ouverture du 28/10 dans la version fusionnée) | durabilité du fournisseur ; copie dans le bucket hors site à chaque sauvegarde ; le versionnement n'est plus vérifié depuis C2-07 | réplication vers un second site, selon le fournisseur (US-070) |

## 4. Sauvegardes

Décrites dans [BACKUP.md](BACKUP.md) : sauvegarde chiffrée, copie hors
site, surveillance, restauration prouvée. La haute disponibilité ne les
remplace pas : une suppression par erreur ou une compromission se réplique
aussi vite que les données.

## 5. Supervision

Ce que l'application expose :

| Signal | Source | Usage |
| --- | --- | --- |
| Vivacité | `GET /health/live`, sans dépendance | redémarrage du conteneur ; `HEALTHCHECK` de l'image |
| Disponibilité | `GET /health/ready` : base, configuration, stockage | retrait de l'instance par le répartiteur |
| Version déployée | `GET /health/version`, réservé aux administrateurs | contrôle après déploiement |
| Dernière exécution des tâches | option `cron.last_run`, page d'état de l'administration | alerte si plus de cinq minutes |
| Sauvegardes | `scripts/backup/check.sh` | alerte si absente, ancienne ou altérée |
| Chaîne d'audit | `php bin/console app:security:verify-audit-log` | contrôle d'intégrité périodique |
| Bucket | `php bin/console app:storage:check` | contrôle après changement de configuration |
| Journaux | `var/log/app-*.log`, `var/log/error-*.log` ; sortie standard pour nginx, php-fpm, cron | collecte |

Ce qui reste à fournir : un outil de supervision qui interroge ces
signaux, des métriques système, la collecte des journaux. Aucun n'est
choisi.

## 6. Alertes

| Alerte | Déclencheur | État |
| --- | --- | --- |
| Sauvegarde en échec ou manquante | `backup.sh`, `check.sh` | livrée ; canal à choisir (`BACKUP_ALERT_COMMAND`) |
| Instance indisponible | `/health/ready` en échec | à brancher sur la supervision |
| Tâches planifiées arrêtées | `cron.last_run` ancien | à brancher |
| Tâche planifiée en échec | entrée `cron_listener_failed` de niveau critique dans `var/log/error-*.log` ; les tâches suivantes continuent (C2-36) ; `cron.php` sort en code 1 | à brancher |
| Courriel non remis | entrée `email_delivery_failed` de niveau critique dans `var/log/error-*.log` (C2-37) | à brancher |
| Erreurs applicatives | `var/log/error-*.log` | à brancher |
| Espace disque, charge, mémoire | système | à brancher |
| Expiration du certificat TLS | répartiteur | à brancher |

Le canal, les destinataires et l'astreinte sont des décisions
d'exploitation. Ils ne sont pas fixés ici.

## 7. Déploiement sur plusieurs environnements

| Environnement | Rôle | État |
| --- | --- | --- |
| Développement | poste du développeur, `docker compose up` avec le fichier de surcharge | en place |
| Intégration continue | tests sur SQLite et MySQL 8.4.10 ; stockage S3 reporté après l'ouverture du 28/10 dans la version fusionnée | en place, dix jobs, non imposés tant que la protection de `main` n'existe pas (US-151) |
| Recette | pile Docker de référence, `ENVIRONMENT=prod` | en place |
| Production | à construire | hébergeur et outil à décider (US-054, US-055) |

Règles déjà appliquées, à conserver en production :

| Règle | Mécanisme |
| --- | --- |
| Même image sur tous les environnements | image épinglée par digest, commit inscrit par `BUILD_SHA` |
| Configuration par l'environnement | variables documentées dans `.env.example`, contrôlées par un test |
| Refus de démarrer sur une configuration dangereuse | gardes de production : secrets, base, stockage |
| Migrations rejouées sur MySQL à chaque changement | job CI |
| Mise à jour et retour arrière | procédure de DEPLOYMENT.md, rejouée |

Avec plusieurs instances, la mise à jour se fait instance par instance
derrière le répartiteur. Deux conditions : les migrations sont lancées une
fois avant les instances (`RUN_MIGRATIONS=false` sur celles-ci), et une
migration doit rester compatible avec la version précédente du code le
temps du déploiement. Cette seconde condition n'est pas vérifiée
aujourd'hui : la procédure actuelle arrête l'instance unique pendant la
mise à jour.

## 8. Ce qui manque pour la haute disponibilité

| Élément | Nature |
| --- | --- |
| Répartiteur, base répliquée, secrets et journaux centralisés | infrastructure, voir TARGET_ARCHITECTURE.md paragraphe 5 |
| Écarts applicatifs pour plusieurs instances | développement, même paragraphe |
| Essai de bascule de la base | à faire sur l'infrastructure retenue |
| Supervision et alertes | outil et astreinte à choisir |
| Niveau de service visé | décision de l'acquéreur (US-086, US-092) |

## 9. Périmètre applicatif confirmé pour le chantier infrastructure (C-076)

Confirmé le 10/11/2026 pour le procès-verbal de L'AGENCE X. Statut :
**planifié — chantier infrastructure**.

Déjà livré sur `main` et vérifié dans le code :

| Élément | Où |
| --- | --- |
| Sessions sans état | JWT signé, révocation en base |
| Tâches planifiées exécutées une seule fois | `CronRunGuard`, verrou nommé MySQL (US-090, `CronRunGuardTest`) |
| Registre des modèles hors de l'image | `var/registry/registry.json` (`ModelRegistry::STORED`) |
| Secrets BYOK et HMAC par l'environnement | `EnvironmentKeyEncryptionKeyProvider` |

Reste à faire côté application, avant d'ajouter une seconde instance :

| Travail | Test d'acceptation |
| --- | --- |
| 1. Uploads publics et embeddings partagés en stockage objet (`STORAGE_DRIVER=s3`, C-103) — socle livré sur `main` ; restent le choix du bucket de production (US-070) et la couverture des entités V5.1 sur `/uploads/` | deux instances sur le même bucket : un fichier envoyé par l'une se lit et se supprime par l'autre ; `/health/ready` signale un bucket injoignable |
| 2. Cache partagé (Redis ou base) à la place de `var/cache` local, pour la limite de débit et l'invalidation | une limite de débit atteinte sur une instance refuse aussi la requête suivante sur l'autre ; un vidage de cache sur l'une est vu par l'autre |
| 3. Migrations lancées une seule fois par déploiement, hors de l'entrypoint de chaque conteneur | trois conteneurs démarrent sur la même base avec `RUN_MIGRATIONS=false` ; une seule étape de déploiement applique les migrations, et une migration reste compatible avec la version précédente du code |
| 4. Essai multi-instances de bout en bout | deux instances derrière un répartiteur : parcours release complet, coupure d'une instance pendant le parcours sans perte de session ni double exécution des tâches |

Hors de ce périmètre (infrastructure) : répartiteur, base répliquée,
journaux et secrets centralisés, supervision (paragraphe 8).
