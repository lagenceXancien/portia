# US-071 / US-072 / US-074 / US-075 / US-076 — Stockage objet des fichiers

**Statut sur `main` (point C-103, 10/11/2026) : le stockage objet complet est de retour.** La fusion V5.1 (`1c90e44`) l'avait retiré au profit d'une variante réduite aux fichiers privés (`PRIVATE_STORAGE_DRIVER`). Le code de la version auditée (`664b20b3f`) est remis sur `main` et adapté à la V5.1, sans rien retirer de celle-ci. Ce qui suit, à partir de « Date », décrit la recette du lot 2 et reste valable pour ce code.

### Ce qui revient sur `main`

- `STORAGE_DRIVER=local|s3` et les variables `S3_*` (`bootstrap/container.php`, `config.storage`, `ObjectStorageConfiguration`) sont de nouveau la source de vérité ; une configuration incomplète ou dangereuse arrête le démarrage.
- Les trois zones (fichiers publics, fichiers privés, index) passent dans le bucket ; l'adaptateur `s3` est toujours connu, et un fichier se lit, se supprime et s'efface (RGPD) dans le stockage enregistré avec lui (`StorageResolver`, `FileService`, `PrivacyStorageEraser`). La reprise d'une suppression enregistrée (`FileService::deleteRecordedObject`, ajoutée par la V5.1 pour les Agents) passe aussi par ce résolveur.
- Adresse stable `/uploads/<clé>` : contrôle d'accès (`StoredFileAccessControl`), puis redirection vers une URL du bucket signée (`StoredFileRequestHandler`, `StoredFileDelivery`) ; URL signées par l'application (`Cdn::getTemporaryUrl`, `StoredFileUrlSigner`) pour l'API, les fournisseurs d'IA (Luma, entrées image et vidéo) et les pages publiques (présentations client, canvas partagés du Studio).
- Commandes `app:storage:check` et `app:storage:migrate` ; sonde du bucket dans `/health/ready` ; témoin du nettoyage Luma dans le bucket.

### Compatibilité

- Sans variable, rien ne change : `STORAGE_DRIVER` vaut `local` par défaut, la recette reste sur le disque.
- `PRIVATE_STORAGE_DRIVER=s3` et `PRIVATE_STORAGE_S3_*` (V5.1) restent lus tels quels, comme réglage déprécié des seuls fichiers privés, quand `STORAGE_DRIVER` ne vaut pas `s3` : mêmes objets, à la racine du bucket, avec la chaîne d'identifiants AWS. `scripts/qa-agents-s3.*` et `run-release-authenticated-e2e.mjs` ne changent pas. Avec `STORAGE_DRIVER=s3`, ce sont les `S3_*` qui s'appliquent.

### Tests du retour (10/11/2026)

| Suite | Résultat |
| --- | --- |
| Stockage objet sur serveur S3 réel (`phpunit.s3.xml`, SeaweedFS 4.48 épinglé, Windows) | 46 tests : les 39 de l'audit et les 7 de la copie hors site ; 44 réussis, 2 échecs propres à Windows (droits `0600` du journal, `stream_socket_pair`) |
| `app:storage:check --create-bucket` sur le même serveur | lecture anonyme refusée, lecture signée 200, chiffrement `AES256` |
| Unitaires `tests/Unit/File` (Linux, image PHP 8.2) | 49 tests, OK |
| Unitaires `tests/Unit/Shared` (Linux) | 360 tests, OK (3 ignorés) |
| Requêtes du contrôle d'accès sur MySQL (`StoredFileAccessQueryTest`) | 3 tests, OK (MySQL 8.4.10, base migrée à neuf) |

Adaptation à la V5.1 : en mode d'accès `enforce` (défaut de la V5.1), un élément est partagé avec l'espace par une autorisation d'espace, plus seulement par sa visibilité ; `StoredFileAccessTest` crée cette autorisation.

### Limites connues

- Le contrôle d'accès de `/uploads/` connaît les références de la version auditée : éléments de bibliothèque, messages, sources, préréglages, imports. Les fichiers que seuls des objets ajoutés par la V5.1 référencent (missions des Agents, réunions, dossiers, Studio…) n'y sont lisibles que par un administrateur ou par une URL signée ; de même, les chemins V5.1 qui donnent à un fournisseur l'URL enregistrée d'un fichier (`getUrl`) plutôt qu'une URL signée. À couvrir avant de passer un serveur en `STORAGE_DRIVER=s3`.
- Le job CI `object-storage-integration` de la version auditée est remis dans `.github/workflows/ci.yml` (avec SeaweedFS 4.54 épinglé) et déclaré dans `main-protection.json` ; l'administrateur du dépôt doit mettre à jour la règle GitHub pour qu'il devienne requis.
- Aucun bucket de production : la décision US-070 reste attendue.

Date : 2026-09-29. Documentation :
[docs/infrastructure/STORAGE.md](../../infrastructure/STORAGE.md). Journal
de la recette : [US-071-object-storage-log.txt](US-071-object-storage-log.txt).

Environnement de recette : pile Docker isolée, `ENVIRONMENT=prod`,
MySQL 8.0.46 (exécuté sur 8.0 ; à rejouer sur 8.4), stockage compatible S3 SeaweedFS 4.48. Le fournisseur de
production n'est pas encore choisi (US-070) : le code livré fonctionne avec
tout fournisseur compatible S3.

## État des stories de l'epic EP-05

| Story | Sujet | État |
| --- | --- | --- |
| US-070 | Choix du fournisseur | note de décision prête, **décision de l'acquéreur attendue** |
| US-071 | Adaptateur S3 configurable | fait |
| US-072 | Accès sécurisé aux fichiers | fait |
| US-073 | Rétention, cycle de vie, versionnement | note de décision prête, **décision du DPO attendue** |
| US-074 | Migration des fichiers existants | fait |
| US-075 | Tests d'accès | fait |
| US-076 | Documentation | fait |

## Écart avec la fiche US-071

La fiche demande MinIO dans l'environnement de développement. MinIO n'est
plus distribué : ses images ont été retirées des registres publics en
octobre 2025 (tentative de téléchargement refusée le 29/09/2026) et son
dépôt est archivé depuis avril 2026. Il est remplacé par SeaweedFS 4.48,
sous licence Apache 2.0, maintenu, épinglé par digest, et qui couvre les
fonctions à tester : URL signées, chiffrement côté serveur, versionnement,
règles de cycle de vie.

## Ce qui a été livré

### US-071 — Adaptateur configurable

- Dépendance `league/flysystem-aws-s3-v3` 3.35.3 avec le SDK AWS 3.398.2,
  réduit au seul service S3 par le mécanisme officiel du SDK : 5 Mo au lieu
  de 83 Mo. Quatre paquets ajoutés, aucune mise à jour collatérale, aucune
  vulnérabilité connue.
- `STORAGE_DRIVER` choisit `local` ou `s3`. Les trois zones de stockage
  passent dans le bucket. La configuration incomplète ou dangereuse arrête
  le démarrage.
- Le stockage objet requis ne se replie jamais en silence sur le répertoire
  public du serveur web.
- Stockage S3 local dans `docker-compose.override.yml`, sous le profil
  `s3` : le démarrage habituel de la recette ne change pas.

### US-072 — Accès sécurisé

- Bucket privé, chiffrement au repos, aucune ACL envoyée.
- Adresse de fichier stable `/uploads/<clé>` : contrôle d'accès par
  l'application, puis redirection vers une URL du stockage signée pour
  `S3_SIGNED_URL_TTL` secondes.
- Le droit de lecture vient de l'élément qui référence le fichier, par les
  règles existantes.
- URL signées par l'application pour les clients d'API, les pages publiques
  de partage et les fournisseurs d'IA.
- Constat critique corrigé au passage : voir
  [US-072-upload-execution-finding.md](US-072-upload-execution-finding.md).

### US-074 — Migration

Commande `app:storage:migrate` : simulation par défaut, reprise, preuve par
taille et empreinte SHA-256, mise à jour des enregistrements, suppression
des sources sur demande, journal, sens inverse pour le retour arrière.

### US-075 — Tests

| Suite | Tests | Où |
| --- | --- | --- |
| Stockage objet, sur serveur S3 réel | 39 | `tests/Integration/S3`, job CI `object-storage-integration` |
| Requêtes de contrôle d'accès sur MySQL | 2 | `tests/Integration/MySql`, job CI `mysql-integration` |
| Unitaires : configuration, signature, choix du stockage, route, réécriture d'URL, effacement | 38 | `tests/Unit`, job CI principal |

| Critère de la fiche | Test |
| --- | --- |
| Téléversement, téléchargement, suppression | `PrivateBucketTest` |
| Accès autorisé | `StoredFileAccessTest` : propriétaire, collègue sur un élément partagé, administrateur, URL signée |
| Accès refusé | `StoredFileAccessTest` : anonyme, autre espace de travail, collègue sur un élément privé, signature expirée ou d'un autre fichier, chemins dangereux |
| Migration des anciens fichiers | `StorageMigrationTest` : simulation, copie, rejeu, reprise, conflit, suppression des sources, zones privées, retour arrière |
| Intégrité | `PrivateBucketTest`, `StorageMigrationTest` : taille, empreinte, relecture |

### US-076 — Documentation

`docs/infrastructure/STORAGE.md` : configuration, variables, politique
d'accès, rétention, migration, retour arrière, supervision, recette locale,
limites connues.

## Preuves de la recette

### Bucket

| Contrôle | Résultat |
| --- | --- |
| Lecture anonyme | refusée, HTTP 403 |
| Lecture avec URL signée | HTTP 200 |
| Chiffrement au repos | `AES256` sur 5 objets sur 5 |
| Texte en clair sur le disque du stockage | aucun |
| URL signée expirée | HTTP 403 |
| URL signée réutilisée pour un autre objet | HTTP 403 |

### Accès par l'application, après migration

| Demande | Résultat |
| --- | --- |
| Image privée, sans session | 404 |
| Image privée, utilisateur d'un autre espace | 404 |
| Image privée, propriétaire | 302, puis 200 : mêmes 70 octets, même empreinte |
| Image privée, administrateur | 302 |
| URL remise par l'API, sans session | 302 |
| Même URL, expiration repoussée par l'appelant | 404 |
| Même URL, appliquée à un autre fichier | 404 |
| Logo du site, sans session | 302, puis 200 |
| Entrée de fournisseur, sans signature | 404 |
| Traversée de répertoire vers la zone privée | 404 |
| Accès direct au bucket, zones publique et privée | 403 |

### Migration

| Étape | Résultat |
| --- | --- |
| Simulation | 5 fichiers prévus, rien d'écrit |
| Exécution | 5 copiés et relus ; l'enregistrement passe de `local` à `s3` |
| Rejeu | 5 vérifiés, aucune copie |
| Suppression des sources | 0 fichier utilisateur restant sur le disque |
| Journal | une ligne par fichier, droits `600`, aucun contenu de fichier |
| Retour arrière | 5 fichiers revenus sur le disque, même empreinte, enregistrement revenu à `local` |

### Disponibilité

| Situation | `/health/live` | `/health/ready` | Pages |
| --- | --- | --- | --- |
| Stockage en service | 200 | 200 | 200 |
| Stockage arrêté | 200 | 503 en 0,7 s | 200 |
| Stockage redémarré | 200 | 200 après 15 s | 200 |

### Refus de démarrage

| Configuration | Message |
| --- | --- |
| `STORAGE_DRIVER=s3` sans bucket ni identifiants | `STORAGE_DRIVER=s3 requires S3_BUCKET, S3_REGION, S3_ACCESS_KEY_ID, S3_SECRET_ACCESS_KEY` |
| Adresse en `http` avec `ENVIRONMENT=prod` | `S3_ENDPOINT must use https` |

## Contrôles automatisés

| Contrôle | Résultat |
| --- | --- |
| PHPUnit, suite unitaire (PHP 8.2) | 1498 tests, OK |
| PHPUnit, suite MySQL | 34 tests, OK |
| PHPUnit, suite stockage objet | 39 tests, OK |
| Tests JavaScript | 85 tests, OK |
| Gate de dette statique | aucune nouvelle dette |
| Semgrep, règles bloquantes | 0 résultat |
| Trivy, dépendances et image | aucune vulnérabilité haute ou critique corrigeable |
| Vérificateur de chaîne d'approvisionnement | aucune erreur ; l'image de stockage de la CI est celle de Compose |

## Limites et suites

- **Production** : le bucket réel reste à créer chez le fournisseur retenu,
  puis à contrôler avec `php bin/console app:storage:check`.
- **Avant suppression des sources**, un fichier migré reste servi par le
  serveur web sans contrôle. La migration n'est terminée qu'après l'étape
  de suppression.
- **Fonctions d'IA** : les chemins qui écrivent des fichiers générés n'ont
  pas été rejoués de bout en bout, faute de clés de fournisseur en recette.
  Ils passent tous par la même interface de stockage, couverte par les
  tests.
- **Constats d'autorisation** relevés pendant l'analyse et non corrigés :
  liste dans le document du constat US-072.
