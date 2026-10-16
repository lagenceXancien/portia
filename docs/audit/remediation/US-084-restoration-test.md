# US-080 à US-085 — Sauvegarde, planification, restauration et test de restauration

Date : 2026-09-30. Documentation :
[docs/infrastructure/BACKUP.md](../../infrastructure/BACKUP.md).

Journaux des essais :

| Journal | Contenu |
| --- | --- |
| [US-084-restoration-test-log.txt](US-084-restoration-test-log.txt) | sauvegarde, sinistre, restauration sur environnement vierge, douze cas d'échec, rétention, variante par phrase secrète |
| [US-082-schedule-log.txt](US-082-schedule-log.txt) | déclenchement par systemd, échec planifié, sauvegarde manquante |
| [US-081-object-storage-backup-log.txt](US-081-object-storage-backup-log.txt) | sauvegarde avec les fichiers dans un bucket, versionnement (antérieur à C2-07 : depuis, les fichiers sont copiés dans le bucket hors site, que le versionnement soit actif ou non) |
| artefact CI `docker-stack-<sha>` (`backup.log`, `restore.log`, `backup-manifest.json`) | C2-09, CI de la branche du lot 2 (job absent de la CI fusionnée, il revient avec l'étape Docker) : à chaque PR, sauvegarde puis restauration réelles sur une pile jetable, base détruite entre les deux, comparaison tables et empreintes de fichiers par `restore.sh`, fichier témoin et connexion administrateur revérifiés |

Environnement d'essai : copie isolée du dépôt, pile Docker de production
(`docker-compose.yml` seul, `ENVIRONMENT=prod`), MySQL 8.0.46 (exécuté sur 8.0 ; à rejouer sur 8.4), deux serveurs
S3 SeaweedFS 4.48 distincts, l'un pour les sauvegardes hors site, l'autre
pour les fichiers de l'application. Données d'essai : 41 utilisateurs,
600 éléments de bibliothèque, 200 fichiers enregistrés, 281 fichiers sur
disque pour 12,6 Mo, un journal d'audit chaîné. Ce n'est pas la production.

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-080 | Script de sauvegarde MySQL | fait ; la durée de rétention attend US-086 |
| US-081 | Sauvegarde des fichiers | fait |
| US-082 | Planification et alerte | fait ; la fréquence et le canal d'alerte sont à régler par l'exploitant |
| US-083 | Script de restauration | fait |
| US-084 | Test de restauration documenté | fait ; la comparaison au RTO attend US-086 |
| US-085 | Documentation d'exploitation | faite ; RPO et RTO marqués « à décider » |
| US-086 | Objectifs RTO / RPO | [note de décision](US-086-rto-rpo-decision.md) prête, **décision de l'acquéreur attendue** |

## Critères d'acceptation

### US-080 — Script de sauvegarde de la base

| Critère | Preuve |
| --- | --- |
| Dump cohérent | `mysqldump --single-transaction`, fin de dump contrôlée ; le dump est chargé dans une base temporaire avant d'être déclaré bon |
| Compression, chiffrement, horodatage | `database.sql.gz.gpg` dans un jeu nommé par sa date UTC ; aucun texte en clair trouvé dans les artefacts (journal, section 1) |
| Rétention définie | purge par `BACKUP_RETENTION_DAYS`, prouvée : deux jeux de 28 et 9 jours supprimés, un jeu de 4 jours gardé (section 9). **La valeur n'est pas fixée** : elle relève de US-086 |

### US-081 — Sauvegarde des fichiers

| Critère | Preuve |
| --- | --- |
| Sauvegarde du volume uploads | `files.tar.gz.gpg` : `public/uploads` et `var/private`, 281 fichiers, SHA-256 de chacun gardé dans le jeu |
| Après EP-05 : versionnement du bucket | essai du 30/09, antérieur à C2-07 : la sauvegarde lisait l'état du versionnement et échouait, base sauvegardée, s'il était désactivé ; depuis C2-07, elle ne le vérifie plus ; un fichier écrasé puis supprimé a été rétabli à l'identique depuis sa version (journal stockage objet, sections 2 à 4) |
| Stockage hors du serveur | copie dans un bucket distinct, identifiants distincts ; la restauration de l'essai part de cette seule copie |

La réplication du bucket vers un second site dépend du fournisseur (US-070).
Le script ne peut pas la constater : l'exploitant la déclare par
`BACKUP_REQUIRE_BUCKET_VERSIONING=false`.

### US-082 — Automatisation

| Critère | Preuve |
| --- | --- |
| Planification | unités systemd livrées, validées par `systemd-analyze verify` ; un minuteur réel a déclenché la sauvegarde (journal planification, section 1) ; équivalent cron documenté |
| Alerte si une sauvegarde échoue | base arrêtée : unité en échec, une alerte émise (section 3) |
| Alerte si une sauvegarde manque | dernier jeu de 87 heures pour une limite de 24 : une alerte émise (section 4) |

### US-083 — Script de restauration

| Critère | Preuve |
| --- | --- |
| Restauration de la base | 78 tables, comparées une à une avec le jeu : lignes et somme de contrôle |
| Restauration des fichiers | 281 fichiers, SHA-256 de chacun comparé |
| Procédure de test décrite | [BACKUP.md](../../infrastructure/BACKUP.md), paragraphes 9 et 10 |

### US-084 — Test de restauration

| Critère | Preuve |
| --- | --- |
| Test complet sur environnement vierge | volumes, image, fichier `.env` et sauvegardes locales détruits ; pile reconstruite ; restauration depuis la copie hors site (sections 3 à 5) |
| Intégrité : empreintes, comptage | `identical to the backup` ; comptages identiques à la référence ; fichier témoin de même SHA-256 |
| `/health` vert | `/health/live` et `/health/ready` en 200 |
| Connexion | compte restauré connecté, HTTP 200 ; mauvais mot de passe refusé, HTTP 401 |
| Fichiers accessibles | fichier témoin servi en 200 ; bibliothèque de l'utilisateur rendue |
| Chaîne d'audit | `Security audit chain verified` après restauration |
| Durée mesurée | voir ci-dessous ; **non comparée au RTO, qui n'est pas décidé** |

Durées mesurées, en secondes, sur trois exécutions complètes :

| Opération | 29/09, 1re | 29/09, 2e | 30/09 |
| --- | --- | --- | --- |
| Sauvegarde, vérification et copie hors site comprises | 14 | 13 | 23 |
| Reconstruction de la pile vierge | 78 | 77 | 113 |
| Restauration depuis la copie hors site | 26 | 24 | 32 |
| De la reconstruction à l'application saine | 107 | 104 | 151 |

Le journal versionné est celui du 30/09, exécuté avec les scripts livrés.
Les deux exécutions du 29/09 ont servi à la mise au point ; leurs journaux
ne sont pas conservés. L'écart du 30/09 vient de la machine, tout juste
démarrée. Le volume d'essai est petit : ces durées ne prédisent pas celles
de la production.

### US-085 — Documentation d'exploitation

| Critère | Emplacement dans BACKUP.md |
| --- | --- |
| RPO et RTO cibles | paragraphe 1, « à décider » avec renvoi à US-086 |
| Fréquence | paragraphe 7 ; valeur d'exemple à remplacer selon le RPO |
| Lieu de stockage | paragraphe 5 |
| Procédure en cas de sinistre | paragraphe 9 |

## Cas d'échec vérifiés

| Cas | Résultat | Alerte |
| --- | --- | --- |
| Artefact altéré d'un octet | surveillance et restauration refusent ; application intacte | oui |
| Empreintes réécrites après altération | GnuPG refuse le déchiffrement ; rien n'est écrit | sans objet |
| Dernière sauvegarde trop ancienne | échec | oui |
| Aucune sauvegarde | échec | oui |
| Âge maximal non décidé | refus, code 2 | oui |
| Aucun chiffrement configuré | refus, aucun fichier écrit | oui |
| Configuration lisible par d'autres comptes | refus, code 2 | non, la commande d'alerte n'est pas encore lue |
| Base arrêtée pendant la sauvegarde | échec, aucun reste sur le disque | oui |
| Bucket hors site injoignable | échec, jeu local gardé | oui |
| Bucket hors site en HTTP clair en production | refus | oui |
| Copie hors site incomplète | échec | oui |
| Mauvaise clé privée | refus, données inchangées | sans objet |
| Base non vide sans `--replace-existing` | refus | sans objet |

## Ce qui a été livré

| Élément | Fichiers |
| --- | --- |
| Scripts | `scripts/backup/backup.sh`, `restore.sh`, `check.sh`, `lib.sh` |
| Modèle de configuration | `scripts/backup/backup.env.example`, sans durée par défaut |
| Planification | `scripts/backup/systemd/` : deux services, deux minuteurs |
| Copie hors site | commande `app:backup:vault`, classe `BackupVault`, variables `BACKUP_S3_*` |
| Documentation | `docs/infrastructure/BACKUP.md` |
| Intégration continue | analyse ShellCheck des scripts, image épinglée par digest |

## Tests automatisés

| Suite | Tests | Résultat |
| --- | --- | --- |
| `BackupVaultTest`, unitaire : configuration, HTTPS, noms acceptés | 25 | réussis |
| `BackupScriptsContractTest` : promesses des scripts lues dans leur source | 8 | réussis |
| `BackupVaultTest`, intégration S3 : aller-retour de 9,6 Mo, lecture depuis un tube, chiffrement au repos | 5 | réussis |
| Suite PHPUnit complète | 1 531 | réussis |
| Suite d'intégration S3 complète | 44 | réussis |
| ShellCheck 0.10.0 sur les quatre scripts | | aucune remarque |
| Barrière de dette statique | | aucune régression |

## Limites et points ouverts

- Les valeurs de RPO, de RTO et de rétention ne sont pas fixées (US-086).
- Le canal d'alerte n'est pas choisi : `BACKUP_ALERT_COMMAND` est vide dans
  le modèle. Sans lui, un échec n'est visible que dans le journal systemd.
- L'essai n'a pas été exécuté sur la production ni sur un volume réel.
- Aucune restauration à un instant précis : voir BACKUP.md, paragraphe 11.
- Le test de restauration périodique et son responsable relèvent de US-088.
- Observation faite pendant l'essai : la commande de création de compte
  (`CreateUserCommand`) échoue quand l'envoi de courriel n'est pas configuré.
  Sans lien avec les sauvegardes, à traiter à part.
