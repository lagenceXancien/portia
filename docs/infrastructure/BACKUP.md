# Sauvegarde et restauration

Comment la base et les fichiers des utilisateurs sont sauvegardés, surveillés
et restaurés (US-080 à US-085). Les comportements décrits ont été vérifiés le
30/09/2026 par une restauration complète sur un environnement vierge ; les
preuves sont dans le
[dossier de remédiation](../audit/remediation/US-084-restoration-test.md).

Documents liés : [déploiement](DEPLOYMENT.md), [base de données](DATABASE.md),
[stockage objet](STORAGE.md).

## 1. Objectifs de reprise

| Objectif | Valeur | Origine |
| --- | --- | --- |
| RPO, perte de données acceptable | **à décider** | acquéreur, US-086 |
| RTO, durée d'interruption acceptable | **à décider** | acquéreur, US-086 |
| Durée de conservation des sauvegardes | **à décider** | acquéreur et DPO, US-086 et US-073 |

Ces trois valeurs ne sont pas fixées par le développement. La
[note de décision](../audit/remediation/US-086-rto-rpo-decision.md) donne
les durées mesurées et ce que chaque choix entraîne. Tant qu'elles ne sont
pas décidées, les scripts refusent de deviner : aucune purge n'a lieu, et la
surveillance refuse de démarrer sans âge maximal.

Ce que les valeurs commandent une fois décidées :

| Décision | Réglage |
| --- | --- |
| RPO | fréquence du minuteur `avatawork-backup.timer`, et `BACKUP_MAX_AGE_HOURS` |
| RTO | à comparer aux durées mesurées du paragraphe 8 |
| Conservation | `BACKUP_RETENTION_DAYS`, et règle de cycle de vie du bucket hors site |

## 2. Ce qui est sauvegardé

| Donnée | Emplacement | Sauvegarde |
| --- | --- | --- |
| Base MySQL | volume `mysql_data` | dump cohérent, chiffré |
| Fichiers, stockage local | volumes `avatawork_uploads` et `avatawork_var` (`var/private`) | archive chiffrée |
| Fichiers, stockage objet | bucket de l'application | copiés dans le bucket hors site sous `files/`, autre bucket et autres identifiants (C2-07) ; le jeu liste ce que contenait le bucket dans `files.index` |
| Secrets de `.env` | gestionnaire de secrets | hors sauvegarde par défaut, voir ci-dessous |

Ce qui n'est pas sauvegardé, parce que reconstruit : l'image applicative
(reconstruite depuis le commit enregistré dans le manifeste), le cache, les
journaux de `var/log`. Le journal d'audit de sécurité est dans la base : il
est sauvegardé avec elle.

**Les secrets conditionnent la restauration.** Le fichier `.env` contient les
trousseaux `BYOK_KEK_KEYRING` et `AUDIT_LOG_HMAC_KEYS`. Sans eux, une base
restaurée contient des clés d'API illisibles et un journal d'audit
invérifiable. Ils doivent exister dans le gestionnaire de secrets,
indépendamment du serveur. `BACKUP_INCLUDE_CONFIGURATION=true` ajoute `.env`
au jeu, chiffré : la clé de déchiffrement des sauvegardes protège alors tous
les secrets de l'application.

## 3. Un jeu de sauvegarde

Un jeu est un dossier nommé par sa date UTC, par exemple `20260930T101416Z`.

| Fichier | Contenu | Chiffré |
| --- | --- | --- |
| `database.sql.gz.gpg` | dump de la base | oui |
| `files.tar.gz.gpg` | `public/uploads` et `var/private` du disque local | oui |
| `integrity.tar.gz.gpg` | lignes et somme de contrôle de chaque table, SHA-256 de chaque fichier | oui |
| `configuration.tar.gz.gpg` | `.env`, seulement sur demande | oui |
| `manifest.json` | date, version, commit, tailles, mode de protection des fichiers | non, aucune donnée personnelle |
| `SHA256SUMS` | empreinte de chaque artefact | non |

Propriétés vérifiées :

| Propriété | Mécanisme |
| --- | --- |
| Dump cohérent sans verrouiller les tables | `mysqldump --single-transaction` |
| Dump prouvé restaurable | chargé dans une base temporaire du même serveur, puis mesuré |
| Rien en clair hors du serveur | compression puis chiffrement GnuPG AES-256 avant toute écriture |
| Altération détectée | `SHA256SUMS`, puis contrôle d'intégrité de GnuPG au déchiffrement |
| Jeu incomplet jamais pris pour un jeu | écriture dans `<date>.partial`, renommé à la fin |
| Aucun reste en cas d'échec | dump, base temporaire et dossier partiel supprimés |

La vérification du dump demande, un instant, une seconde copie de la base
sur le serveur. `BACKUP_VERIFY_DUMP=false` la désactive pour une base trop
volumineuse ; l'intégrité est alors lue sur la base vivante.

## 4. Chiffrement et garde des clés

| Mode | Réglage | Qui peut lire les sauvegardes |
| --- | --- | --- |
| Clé publique, recommandé | `BACKUP_GPG_PUBLIC_KEY_FILE` | le détenteur de la clé privée ; le serveur ne peut pas relire ses propres sauvegardes |
| Phrase secrète | `BACKUP_PASSPHRASE_FILE` | quiconque lit ce fichier sur le serveur |

Sans l'un des deux, la sauvegarde refuse de s'exécuter.

Créer la paire de clés, sur un poste d'administration et non sur le serveur :

```bash
gpg --quick-generate-key "Avatawork backup <ops@example.com>" rsa4096 encr never
gpg --armor --export "Avatawork backup" > backup-public-key.asc
gpg --armor --export-secret-keys "Avatawork backup" > backup-private-key.asc
```

La clé publique va sur le serveur. La clé privée va dans le gestionnaire de
secrets, en deux exemplaires sur deux supports. Elle n'est amenée sur un
serveur que le temps d'une restauration. **Une clé privée perdue rend toutes
les sauvegardes illisibles** : sa restitution se teste en même temps que la
restauration.

## 5. Où vont les sauvegardes

| Copie | Emplacement | Réglage |
| --- | --- | --- |
| Locale | `BACKUP_DIR`, sur un autre disque que les données | obligatoire |
| Hors site | bucket S3 distinct de celui de l'application | `BACKUP_S3_*` |

La copie locale seule ne protège pas de la perte du serveur. Le critère
« stockage hors du serveur de production » n'est rempli qu'avec la copie hors
site.

Règles pour le bucket hors site :

| Règle | Raison |
| --- | --- |
| Bucket et identifiants distincts de ceux de l'application | une compromission de l'application n'atteint pas les sauvegardes |
| Identifiants qui écrivent et lisent, sans droit de suppression | un attaquant sur le serveur ne peut pas détruire les sauvegardes |
| Autre fournisseur ou autre région que la production | une panne du fournisseur n'emporte pas les deux |
| `https` obligatoire en production | refus sinon, sauf dérogation `BACKUP_S3_INSECURE_ENDPOINT_ALLOWED` pour une recette locale |
| Purge par règle de cycle de vie du bucket, ou par `app:backup:vault prune` quand les identifiants peuvent supprimer | le script tente la purge hors site après chaque sauvegarde et avertit s'il ne le peut pas (C2-08) |

Les variables `BACKUP_S3_*` sont dans la configuration des scripts. Elles
sont transmises à la seule commande `app:backup:vault`, jamais à
l'application en service. Le choix du fournisseur suit celui de US-070.

## 6. Installation

Prérequis sur l'hôte : Docker Compose, `bash`, `gpg`, `gzip`, `tar`,
`sha256sum`.

```bash
install -d -m 700 /etc/avatawork /var/backups/avatawork
install -m 600 scripts/backup/backup.env.example /etc/avatawork/backup.env
# renseigner /etc/avatawork/backup.env, y déposer la clé publique
BACKUP_CONFIG=/etc/avatawork/backup.env scripts/backup/backup.sh
```

Le fichier de configuration est refusé s'il est lisible par d'autres comptes.

| Commande | Rôle | Code de sortie |
| --- | --- | --- |
| `scripts/backup/backup.sh` | crée un jeu, le copie hors site, purge les anciens | 0 réussi, 1 échec, 2 configuration |
| `scripts/backup/check.sh` | vérifie qu'un jeu récent, complet et copié existe | 0 réussi, 1 échec, 2 configuration |
| `scripts/backup/restore.sh` | restaure un jeu | 0 identique à la sauvegarde, 1 sinon |

## 7. Planification et alertes

Les unités systemd sont dans `scripts/backup/systemd/`.

```bash
cp scripts/backup/systemd/avatawork-backup*.{service,timer} /etc/systemd/system/
# adapter les chemins si le projet n'est pas dans /srv/avatawork
systemctl daemon-reload
systemctl enable --now avatawork-backup.timer avatawork-backup-check.timer
systemctl list-timers 'avatawork-*'
```

| Unité | Rôle | Fréquence livrée |
| --- | --- | --- |
| `avatawork-backup.timer` | lance la sauvegarde | exemple : chaque jour à 02:15 UTC, **à remplacer selon le RPO** |
| `avatawork-backup-check.timer` | lance la surveillance | exemple : chaque heure |

Les deux minuteurs rattrapent une exécution manquée pendant un arrêt du
serveur. Avec cron, l'équivalent est :

```cron
15 2 * * *  BACKUP_CONFIG=/etc/avatawork/backup.env /srv/avatawork/scripts/backup/backup.sh
0 * * * *   BACKUP_CONFIG=/etc/avatawork/backup.env /srv/avatawork/scripts/backup/check.sh
```

`BACKUP_ALERT_COMMAND` reçoit le message d'alerte sur son entrée standard.
Exemples : `mail -s "Avatawork backup" ops@example.com`, ou un `curl` vers
l'outil d'alerte. Le canal d'alerte reste à choisir avec la supervision.

| Situation | Détectée par | Alerte |
| --- | --- | --- |
| La sauvegarde échoue, quelle que soit l'étape | `backup.sh` | oui |
| La copie hors site échoue ; le jeu local est gardé | `backup.sh` | oui |
| Fichiers dans un bucket sans copie hors site (`BACKUP_S3_BUCKET` absent) | `backup.sh`, puis `check.sh` | oui |
| Restauration interrompue en cours d'import | `restore.sh` | oui, depuis C2-08 |
| Configuration inutilisable : pas de chiffrement, outil absent | `backup.sh` | oui |
| Aucune sauvegarde, ou dernière sauvegarde trop ancienne | `check.sh` | oui |
| Artefact manquant ou altéré | `check.sh` | oui |
| Copie hors site absente ou différente, nom et taille | `check.sh` | oui |
| `BACKUP_MAX_AGE_HOURS` non décidé | `check.sh` | oui |

`check.sh` tourne sur son propre minuteur : il voit aussi la sauvegarde qui
n'a jamais démarré. Sans `BACKUP_ALERT_COMMAND`, l'échec reste visible par le
code de sortie et par `journalctl -u avatawork-backup`.

## 8. Restauration

La restauration ne modifie rien avant d'avoir vérifié et déchiffré tous les
artefacts. Elle refuse une base non vide sans `--replace-existing`.

```bash
BACKUP_CONFIG=/etc/avatawork/backup.env scripts/backup/restore.sh --latest --yes
BACKUP_CONFIG=... scripts/backup/restore.sh --set 20260930T101416Z --yes
BACKUP_CONFIG=... scripts/backup/restore.sh --offsite 20260930T101416Z --yes --replace-existing
```

Étapes exécutées : récupération du jeu, contrôle des empreintes,
déchiffrement, arrêt de l'application, chargement de la base, restauration
des fichiers, comparaison table par table et fichier par fichier avec les
valeurs du jeu, redémarrage, attente de l'état sain.

Durées mesurées le 30/09/2026, sur un poste de développement :

| Opération | Durée |
| --- | --- |
| Sauvegarde, vérification du dump et copie hors site comprises | 23 s |
| Reconstruction de la pile vierge, image comprise | 113 s |
| Restauration depuis la copie hors site | 32 s |
| Du début de la reconstruction à l'application restaurée et saine | 151 s |

Volume de l'essai : 78 tables, 1 056 lignes, 281 fichiers, 12,6 Mo. Ces
durées ne valent pas pour un volume de production : elles sont à mesurer de
nouveau sur des données réelles avant de les comparer au RTO.

### Fichiers dans le stockage objet

Reporté après l'ouverture du 28/10 dans la version fusionnée (branche
`fusion/v51`, stockage local seulement). La commande `app:backup:vault`
y est reprise pour la copie hors site du jeu de sauvegarde ; sans bucket
d'application, `mirror-files` répond qu'il n'y a pas de fichiers à copier. Voir [FUSION-V51.md](../audit/remediation/FUSION-V51.md).

Avec `STORAGE_DRIVER=s3`, les fichiers ne sont pas copiés dans le jeu
local : chaque sauvegarde les copie du bucket de l'application vers le
bucket hors site, sous `files/`, par `app:backup:vault mirror-files`
(C2-07). Seuls les objets nouveaux ou modifiés sont transférés ; rien n'est
supprimé du miroir par l'application. Le jeu enregistre dans `files.index`
la liste des objets, avec leur taille et leur empreinte, telle que le
bucket la présentait à ce moment. Proposition (US-073, décision attendue,
approbateur à désigner ; la « décision du 04/10/2026 » n'a pas de trace) : un
bucket d'application **sans versionnement**, la copie hors site étant ce qui
protège les fichiers. Un fichier resté sur le disque local est toujours
archivé.

| Cas | Conduite |
| --- | --- |
| Fichier écrasé ou supprimé | `restore.sh <jeu>` remet les fichiers listés par ce jeu depuis le miroir (`app:backup:vault restore-files`), sans toucher aux objets déjà présents ; `--replace-existing` les écrase |
| Base restaurée à une date antérieure | restaurer le même jeu pour les fichiers : la liste `files.index` correspond à la base de ce jeu ; `php bin/console app:storage:migrate` en simulation liste ensuite les enregistrements sans fichier |
| Pas de bucket hors site | la sauvegarde échoue, base sauvegardée : rien ne protège les fichiers |

Le miroir garde les anciennes versions des fichiers effacés tant que le
bucket hors site les conserve : la purge relève de la règle de cycle de vie
de ce bucket et de la décision US-073.

## 9. Procédure en cas de sinistre

Perte complète du serveur. Chaque étape a été exécutée pendant l'essai.

| Étape | Action | Contrôle |
| --- | --- | --- |
| 1 | Provisionner un serveur, installer Docker, cloner le dépôt au commit du manifeste | `git rev-parse HEAD` égal à `build_sha` |
| 2 | Rétablir `.env` depuis le gestionnaire de secrets | mêmes trousseaux que l'environnement perdu |
| 3 | `BUILD_SHA="$(git rev-parse HEAD)" docker compose -f docker-compose.yml up -d --build` | conteneurs `healthy` |
| 4 | Rétablir `backup.env` et la clé privée de sauvegarde | fichiers en `600` |
| 5 | `restore.sh --offsite <date> --yes --replace-existing` | dernière ligne : `identical to the backup` |
| 6 | Vérifier l'application | `/health/ready` en 200, connexion, un fichier ouvert |
| 7 | `php bin/console app:security:verify-audit-log` | chaîne d'audit vérifiée |
| 8 | Retirer la clé privée du serveur, relancer les minuteurs, lancer une sauvegarde | `check.sh` réussi |

La date du jeu à restaurer se lit dans le bucket hors site :
`docker compose exec -T app php bin/console app:backup:vault list`, avec les
variables `BACKUP_S3_*`.

Les autres scénarios, compromission, erreur de déploiement, panne d'un
fournisseur, relèvent du plan de reprise (US-087).

## 10. Test de restauration

Une sauvegarde n'est prouvée que par une restauration. La procédure de test
est celle du paragraphe 9, sur un environnement qui n'est pas la production :

1. prendre le dernier jeu hors site ;
2. monter une pile vierge sur une autre machine ;
3. restaurer, puis exécuter les contrôles des étapes 5 à 7 ;
4. mesurer la durée et la consigner ;
5. détruire l'environnement de test.

La fréquence de ce test et son responsable sont à fixer par l'acquéreur
(US-088).

En plus de ce test manuel, le job `docker-stack` de la CI de la branche du
lot 2 (absent de la CI fusionnée, il revient avec l'étape Docker) exécutait à chaque
PR `backup.sh` puis `restore.sh --latest --yes --replace-existing` sur une
pile jetable (image construite depuis le commit, MySQL, fichiers sur le
disque local) après avoir détruit la base et un fichier témoin : le job
échoue si la restauration n'est pas « identical to the backup », si le
fichier témoin ne revient pas identique, si l'administrateur ne peut plus se
connecter ou si une alerte a été émise (C2-09). La copie des fichiers d'un
bucket vers le bucket hors site est couverte par la suite S3
(`tests/Integration/S3/BackupFileMirrorTest.php`). Les journaux sont dans
l'artefact `docker-stack-<sha>`.

## 11. Limites connues

| Limite | Conséquence |
| --- | --- |
| Pas de restauration à un instant précis | la perte maximale est l'intervalle entre deux sauvegardes ; un RPO plus court demande les journaux binaires de MySQL ou une base managée |
| La copie hors site passe par un fichier temporaire du conteneur applicatif | prévoir l'espace disque d'un artefact |
| La purge locale ne touche pas le bucket hors site | la conservation hors site se règle par cycle de vie du bucket |
| Après un échec de copie hors site, le jeu n'est pas renvoyé | la sauvegarde suivante est copiée ; `check.sh` alerte entre-temps |
| Les durées sont mesurées sur un petit volume | à refaire sur des données de production |
