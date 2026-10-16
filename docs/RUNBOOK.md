# Runbook opérationnel

Le document à ouvrir pour faire tourner Avatawork sans son auteur (US-141).
Il donne la commande à lancer et le contrôle à faire ; le détail de chaque
sujet est dans le document lié. Les commandes ont été exécutées pendant la
remédiation, sur la recette Docker.

| Je veux | Paragraphe |
| --- | --- |
| Installer le projet sur mon poste | 1 |
| Construire et tester | 2 |
| Déployer ou mettre à jour | 3 |
| Configurer la production | 4 |
| Sauvegarder ou restaurer | 5 |
| Comprendre une panne | 6 |
| Redémarrer un service | 7 |
| Changer un secret | 8 |
| Surveiller | 9 |
| Savoir qui appeler | 10 |

Conventions : les commandes Docker sont lancées depuis le dossier du projet.
En production, toujours avec `-f docker-compose.yml`, qui écarte les outils
de recette. `dc` abrège ci-dessous `docker compose -f docker-compose.yml`.

## 1. Installation locale

Prérequis : Docker avec Compose v2, git. PHP 8.2 et Node 24 ne sont
nécessaires que pour travailler hors conteneur.

```bash
git clone git@github.com:lagenceX/portia.git && cd portia
git config core.hooksPath .githooks
cp .env.example .env
php scripts/generate-env-secrets.php >> .env     # secrets neufs, jamais commités
# renseigner ADMIN_EMAIL, ADMIN_PASSWORD, ADMIN_FIRST_NAME, ADMIN_LAST_NAME dans .env
BUILD_SHA="$(git rev-parse HEAD)" docker compose up -d --build
```

| Contrôle | Attendu |
| --- | --- |
| `docker compose ps` | `avatawork_app` et `avatawork_db` en `healthy` |
| `curl -s http://127.0.0.1:8000/health/ready` | `"status":"ready"` |
| navigateur, `http://127.0.0.1:8000` | connexion avec le compte administrateur |

Sans Docker : [INSTALLATION.md](developer/INSTALLATION.md), paragraphes 3 à 7.

## 2. Construction et tests

| Action | Commande |
| --- | --- |
| Dépendances | `composer install` ; `npm ci` |
| Interfaces | `npm run build` ; en développement `npm run dev` |
| Tests PHP | `php vendor/bin/phpunit --no-coverage` |
| Tests JavaScript | `npm run test:unit` |
| Tests sur MySQL | `php vendor/bin/phpunit -c phpunit.mysql.xml`, base migrée nécessaire |
| Tests du stockage objet | `php vendor/bin/phpunit -c phpunit.s3.xml`, serveur S3 nécessaire |
| Couverture | `composer code-coverage` puis `npm run qa:coverage` |
| Dette statique | `npm run qa:static-debt` |
| Chaîne d'approvisionnement | `npm run qa:supply-chain` |
| Inventaire des licences | `npm run qa:licenses` |
| Scripts de sauvegarde | ShellCheck, voir le job CI |

La référence est la CI : neuf jobs sur chaque pull request et chaque
poussée sur `main`, tous bloquants, mais non imposés tant que la protection de `main` n'existe pas (US-151).
Une branche ne doit se fusionner que verte. Détail :
[DEVELOPMENT-GUIDE.md](developer/DEVELOPMENT-GUIDE.md), paragraphes 11 et 12 ;
couverture : [COVERAGE.md](developer/COVERAGE.md).

À savoir avant de pousser :

| Changement | À faire dans le même commit |
| --- | --- |
| Dépendance Composer ou npm | `node scripts/license-inventory.mjs --write` |
| Tests ajoutés | `node scripts/coverage-gate.mjs --update` si la couverture monte |
| Nouvelle variable d'environnement | la décrire dans `.env.example` |
| Nouvel hôte externe appelé | l'ajouter à [EXTERNAL-SUPPLIERS.md](developer/EXTERNAL-SUPPLIERS.md) |
| Nouvelle route | `php bin/sync-openapi-routes.php` |

## 3. Déploiement et mise à jour

Procédure complète : [DEPLOYMENT.md](infrastructure/DEPLOYMENT.md).

Mise à jour d'une installation existante :

```bash
BACKUP_CONFIG=/etc/avatawork/backup.env scripts/backup/backup.sh   # 1. sauvegarder
git fetch && git checkout <commit ou tag>                          # 2. code
BUILD_SHA="$(git rev-parse HEAD)" docker compose -f docker-compose.yml up -d --build   # 3. démarrer
```

| Contrôle après déploiement | Attendu |
| --- | --- |
| `dc ps` | conteneurs `healthy` |
| `/health/ready` | 200 |
| `/health/version`, connecté en administrateur | le commit déployé |
| `dc logs app` | migrations appliquées, aucune erreur |
| `scripts/backup/check.sh` | réussi |

Les migrations de schéma s'exécutent au démarrage. Le cache est vidé à
chaque démarrage. Retour arrière :

```bash
git checkout <commit précédent>
BUILD_SHA="$(git rev-parse HEAD)" docker compose -f docker-compose.yml up -d --build
```

Le retour arrière du code seul n'est sûr que si la mise à jour ne contenait
pas de migration incompatible. Sinon : restaurer la sauvegarde de l'étape 1,
puis redéployer le commit précédent.

## 4. Configuration de la production

| Sujet | Où | Document |
| --- | --- | --- |
| Variables d'environnement | `.env`, modèle `.env.example` | [CONFIGURATION-AND-INTEGRATIONS.md](developer/CONFIGURATION-AND-INTEGRATIONS.md) |
| Clés des fournisseurs : IA, paiement, courriel | administration, stockées chiffrées en base | [EXTERNAL-SUPPLIERS.md](developer/EXTERNAL-SUPPLIERS.md), paragraphe 9 |
| Base MySQL | `.env` | [DATABASE.md](infrastructure/DATABASE.md) |
| Stockage des fichiers | `.env` | [STORAGE.md](infrastructure/STORAGE.md) |
| Sauvegardes | `/etc/avatawork/backup.env` | [BACKUP.md](infrastructure/BACKUP.md) |
| Reverse proxy et TLS | devant le port 8000 ; `TRUSTED_PROXY_IPS` dans `.env` | [DEPLOYMENT.md](infrastructure/DEPLOYMENT.md), paragraphe 8 |

L'application refuse de démarrer sur une configuration dangereuse. Le
message est dans `dc logs app` ; le tableau des refus est dans
[DEPLOYMENT.md](infrastructure/DEPLOYMENT.md), paragraphe 7.

Après une installation neuve, à faire dans l'administration :

| Réglage | Pourquoi |
| --- | --- |
| Domaine du site et HTTPS | les liens des courriels en dépendent |
| Serveur SMTP, transport `smtp` | **sans lui, les courriels sont abandonnés sans erreur** |
| Au moins une clé de modèle de langage | sans elle, le chat ne répond pas |
| Passerelle de paiement | pour vendre |

L'hébergeur, le proxy et l'outil d'infrastructure de la production cible
ne sont pas encore choisis (US-054, US-055).

## 5. Sauvegarde et restauration

Procédure complète : [BACKUP.md](infrastructure/BACKUP.md).

| Action | Commande |
| --- | --- |
| Sauvegarder maintenant | `BACKUP_CONFIG=/etc/avatawork/backup.env scripts/backup/backup.sh` |
| Vérifier la dernière sauvegarde | `BACKUP_CONFIG=… scripts/backup/check.sh` |
| Restaurer la dernière | `BACKUP_CONFIG=… scripts/backup/restore.sh --latest --yes --replace-existing` |
| Restaurer depuis la copie hors site | `BACKUP_CONFIG=… scripts/backup/restore.sh --offsite <date> --yes --replace-existing` |
| Voir la planification | `systemctl list-timers 'avatawork-*'` |
| Lire le journal | `journalctl -u avatawork-backup` |

Une restauration se termine par `identical to the backup`. Toute autre fin
est un échec. La restauration demande la clé privée de sauvegarde et le
fichier `.env` d'origine : sans les trousseaux de `.env`, les clés des
fournisseurs et le journal d'audit restaurés sont inutilisables.

Perte complète du serveur : [BACKUP.md](infrastructure/BACKUP.md),
paragraphe 9. Autres sinistres :
[DISASTER_RECOVERY.md](infrastructure/DISASTER_RECOVERY.md).

## 6. Diagnostic d'incident

Commencer par ces quatre commandes :

```bash
dc ps                                           # état des conteneurs
curl -s http://127.0.0.1:8000/health            # composant par composant
dc logs --since 30m app | tail -100             # nginx, php-fpm, cron
dc exec app sh -c 'tail -n 50 "$(ls -t var/log/error-*.log | head -1)"'   # dernières erreurs applicatives
```

| Symptôme | Cause probable | Vérification | Action |
| --- | --- | --- | --- |
| Site injoignable | conteneur arrêté, proxy, DNS, certificat | `dc ps` ; `curl` sur le port 8000 depuis le serveur | si le port local répond, le problème est devant : proxy ou DNS |
| Conteneur `unhealthy` | php-fpm ou nginx ne répond pas | `dc logs app` | paragraphe 7 |
| Le conteneur redémarre en boucle | refus de démarrage | `dc logs app`, première erreur | DEPLOYMENT.md, paragraphe 7 |
| `/health` : `database` à faux | MySQL arrêté, mot de passe, réseau | `dc ps db` ; `dc logs db` | redémarrer `db` ; vérifier `.env` |
| `/health` : un dossier à faux | droits ou disque plein | `dc exec app df -h` | libérer de l'espace ; vérifier les volumes |
| `/health` : stockage à faux | bucket injoignable ou clés | `dc exec -u www-data app php bin/console app:storage:check` | STORAGE.md |
| Erreur 500 sur une page | exception applicative | `var/log/error-*.log` | lire la trace ; chercher le commit récent |
| Connexion impossible pour tous | captcha de Google en panne, trousseau d'audit absent | `var/log/error-*.log` | désactiver le captcha dans l'administration ; vérifier `AUDIT_LOG_HMAC_KEYS` |
| « La génération a échoué » | fournisseur d'IA, clé, quota | `var/log/error-*.log` | [SERVICE_CONTINUITY.md](infrastructure/SERVICE_CONTINUITY.md), paragraphe 2 |
| Images ou vidéos jamais terminées | tâches planifiées arrêtées, garde des médias distants désactivée | page d'état de l'administration : dernière exécution | paragraphe 7 ; `SECURITY_PROVIDER_REMOTE_ASSETS_ENABLED` |
| Courriels non reçus | transport non configuré, serveur SMTP | `grep "Failed to send email" var/log/error-*.log` | réglages SMTP de l'administration ; l'application ne renvoie rien d'elle-même |
| Paiement refusé | prestataire, clés, mode test ou réel | journal ; tableau de bord du prestataire | SERVICE_CONTINUITY.md, paragraphe 5 |
| Clés de fournisseurs illisibles | trousseau `BYOK_KEK_KEYRING` changé ou perdu | `dc logs app` au démarrage | remettre la version de clé d'origine |
| Lenteur générale | base, disque, fournisseur qui ne répond pas | `docker stats` ; requêtes en cours : `SHOW FULL PROCESSLIST` dans MySQL | un appel sortant est abandonné après 120 s de silence du fournisseur et dure 600 s au plus, `OUTBOUND_HTTP_IDLE_TIMEOUT` et `OUTBOUND_HTTP_MAX_DURATION` (C2-23) |
| Sauvegarde en alerte | voir le message | `journalctl -u avatawork-backup` | BACKUP.md, paragraphe 7 |
| Soupçon d'intrusion | | `dc exec -u www-data app php bin/console app:security:verify-audit-log` | DISASTER_RECOVERY.md, paragraphe 4.4 ; ne rien effacer |

Où lire :

| Journal | Emplacement |
| --- | --- |
| nginx, php-fpm, tâches planifiées, démarrage | `dc logs app` |
| Application, tout niveau | `var/log/app-AAAA-MM-JJ.log` dans le conteneur, 14 jours |
| Application, erreurs | `var/log/error-AAAA-MM-JJ.log`, 30 jours  ; le fichier du jour n'existe que s'il y a eu une erreur |
| MySQL | `dc logs db` |
| Actions sensibles : connexions, paiements, administration | table `security_audit_log`, chaînée |
| Sauvegardes | `journalctl -u avatawork-backup` |

Les journaux applicatifs sont dans le volume `avatawork_var`. Ils ne
contiennent en principe ni secret ni contenu d'utilisateur ; ne pas les
diffuser sans relecture.

## 7. Redémarrage des services

| Besoin | Commande | Effet |
| --- | --- | --- |
| Redémarrer l'application | `dc restart app` | coupure de quelques secondes ; cache vidé ; migrations rejouées sans effet |
| Redémarrer la base | `dc restart db` | l'application échoue le temps du redémarrage |
| Tout arrêter, données gardées | `dc down` | volumes conservés |
| Tout relancer | `dc up -d` | |
| Reconstruire l'image | `BUILD_SHA="$(git rev-parse HEAD)" dc up -d --build` | |
| Vider le cache | redémarrer l'application, ou bouton de l'administration | |

**Ne jamais lancer `docker compose down -v` en production : `-v` détruit la
base et les fichiers.**

nginx, php-fpm et la boucle des tâches planifiées tournent dans le même
conteneur, sous supervisord, qui relance seul un processus tombé. Il n'y a
pas de commande pour n'en redémarrer qu'un : on redémarre le conteneur.

Tâches planifiées : la boucle appelle `cron.php` chaque minute. Contrôle :
page d'état de l'administration, ou

```bash
dc exec db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -N -e "SELECT value FROM \`option\` WHERE \`key\`=\"cron\"" "$MYSQL_DATABASE"'
```

`last_run` doit dater de moins de deux minutes. Lancer un tour à la main :
`dc exec -u www-data app php cron.php`.

## 8. Rotation des secrets

Règle commune : noter l'ancienne valeur dans le gestionnaire de secrets
avant de la remplacer, modifier `.env`, puis `dc up -d` pour que le
conteneur relise le fichier. Un `restart` ne relit pas `.env`.

| Secret | Procédure | Conséquence |
| --- | --- | --- |
| `JWT_TOKEN` | nouvelle valeur d'au moins 32 caractères ; `dc up -d` | **tous les utilisateurs sont déconnectés** ; les liens de fichiers signés en cours deviennent invalides ; les compteurs de limite de débit repartent de zéro |
| `AUDIT_LOG_HMAC_KEYS` | ajouter une version au trousseau, **sans retirer les anciennes** ; passer `AUDIT_LOG_HMAC_CURRENT_VERSION` à la nouvelle | les nouvelles lignes utilisent la nouvelle clé ; les anciennes restent vérifiables. Retirer une ancienne version rend l'historique invérifiable |
| `BYOK_KEK_KEYRING` | ajouter une version ; passer `BYOK_KEK_CURRENT_VERSION` à la nouvelle ; garder les anciennes | les secrets déjà chiffrés restent lisibles avec leur version. Retirer une version encore utilisée rend les clés des fournisseurs **irrécupérables** |
| Mots de passe MySQL | changer dans MySQL et dans `.env` ; `dc up -d` | coupure brève |
| Clé d'un fournisseur d'IA, de paiement, SMTP | créer la nouvelle clé chez le fournisseur ; la saisir dans l'administration ; tester ; révoquer l'ancienne | aucune coupure si l'ordre est respecté |
| Secret de webhook d'un fournisseur | le changer des deux côtés dans une fenêtre courte | les événements reçus entre-temps sont refusés |
| Clés S3 du stockage et des sauvegardes | nouvelle clé chez le fournisseur ; `.env` ou `backup.env` ; `dc up -d` | vérifier par `app:storage:check` et `check.sh` |
| Clé de chiffrement des sauvegardes | nouvelle paire ; nouvelle clé publique sur le serveur | **garder l'ancienne clé privée** tant que des sauvegardes chiffrées avec elle existent |
| Mot de passe d'un administrateur | page de compte | ses sessions sont révoquées |

Après toute rotation : `/health/ready`, une connexion, une génération, et
`app:security:verify-audit-log`.

En cas de fuite avérée : DISASTER_RECOVERY.md, paragraphe 4.4. Ne pas
détruire l'ancienne clé avant la fin de l'analyse.

L'inventaire des secrets réels, propriétaire et date de rotation de chacun,
se tient hors du dépôt (US-003).

## 9. Supervision

Ce que l'application expose ; aucun outil de supervision n'est encore
branché dessus.

| Signal | Commande ou adresse | Alerte si |
| --- | --- | --- |
| Processus vivant | `GET /health/live` | pas de réponse |
| Prêt à servir | `GET /health/ready` | 503 |
| Détail | `GET /health` | un composant à faux |
| Tâches planifiées | `last_run`, paragraphe 7 | plus de cinq minutes |
| Sauvegardes | `scripts/backup/check.sh`, toutes les heures | code de sortie non nul |
| Erreurs | `var/log/error-*.log` | hausse inhabituelle |
| Chaîne d'audit | `app:security:verify-audit-log` | échec |
| Disque | `df -h`, volumes Docker | plus de 80 % |
| Certificat TLS | proxy | moins de 15 jours |
| Dépenses chez les fournisseurs | tableaux de bord des fournisseurs | dépassement du plafond |

Brancher le répartiteur de charge sur `/health/ready`, jamais sur
`/health/live`. Détail :
[HIGH_AVAILABILITY.md](infrastructure/HIGH_AVAILABILITY.md), paragraphes 5 et 6.

## 10. Qui et quoi

| Sujet | Où |
| --- | --- |
| Architecture du code | [ARCHITECTURE.md](developer/ARCHITECTURE.md), [MODULES.md](developer/MODULES.md) |
| Données | [DATA-AND-PERSISTENCE.md](developer/DATA-AND-PERSISTENCE.md) |
| Sécurité | [SECURITY.md](developer/SECURITY.md) |
| Fournisseurs externes | [EXTERNAL-SUPPLIERS.md](developer/EXTERNAL-SUPPLIERS.md) |
| Licences | [OPEN_SOURCE.md](legal/OPEN_SOURCE.md) |
| Preuves de la remédiation | [audit/remediation/](audit/remediation/README.md) |
| Règles de contribution et de revue | [CONTRIBUTING.md](../CONTRIBUTING.md), [GIT_WORKFLOW.md](GIT_WORKFLOW.md) |

| Rôle | Titulaire |
| --- | --- |
| Responsable d'exploitation | à désigner |
| Astreinte | à organiser |
| Dépositaires des secrets et de la clé privée de sauvegarde | à désigner |
| Contact du vendeur pendant la transition | à inscrire au contrat, US-140 |

## 11. Limites connues de l'exploitation

| Limite | Conséquence |
| --- | --- |
| Une seule instance applicative | toute mise à jour coupe le service quelques secondes |
| Courriels sans relance ni file | un courriel perdu l'est définitivement |
| Aucun outil de supervision branché | une panne n'est vue que par un utilisateur ou par l'alerte des sauvegardes |
| Journaux applicatifs dans un volume | pas de centralisation |
| Extensions et registre des modèles non modifiables depuis l'administration dans l'image Docker | à intégrer à la construction de l'image |
| Production cible non définie | hébergeur, proxy et TLS à décider |
