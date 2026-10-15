# US-023 à US-026 — Suppressions de fichiers (`unlink`)

Date : 2026-09-28. Outils : `grep`, Semgrep 1.172.0 (règle
`php.lang.security.unlink-use`, même version que le rapport d'audit du
24/07/2026), PHPUnit sur PHP 8.2.

## Réconciliation des comptages (US-023)

| Source | Comptage | Explication |
| --- | --- | --- |
| Plan de remédiation (audit) | 23 dans 13 fichiers | ordre de grandeur repris du rapport Semgrep ci-dessous : même nombre d'appels, un fichier de moins ; le rapport Semgrep, joint à l'audit, fait foi et sert de point de départ |
| Rapport Semgrep de l'audit (24/07/2026) | **24 dans 15 fichiers** | 23 dans `src/` (14 fichiers) + 1 dans `migrations/update/Version30200.php` |
| `grep "unlink("` dans `src/` (24/09/2026) | 25 dans 16 fichiers | 23 vrais `unlink()` + 2 faux positifs : la méthode métier `PlanSnapshotEntity::unlink()` et son appel dans `CheckoutRequestHandler`, qui ne touchent pas au système de fichiers |
| Semgrep sur le dépôt avant correction (28/09/2026) | 24 dans 15 fichiers | identique au rapport d'audit |

## Inventaire (état avant correction)

| Fichier | Ligne | Origine du chemin | Influençable par l'utilisateur | Verdict |
| --- | ---: | --- | --- | --- |
| `migrations/update/Version30200.php` | 20 | chemin fixe `<racine>/src/.../ProfileView.php` (script de mise à jour 3.2.0) | non | Justifié : script historique hors `src/`, chemin constant, aucun paramètre ; non migré |
| `src/Ai/Infrastructure/Services/DocumentReader/Readers/WordDocumentReader.php` | 55 | `tempnam()` interne | non | Migré (TEMPORARY) |
| `src/Ai/Infrastructure/Services/OpenAi/ImageService.php` | 135 | `sys_get_temp_dir()` + `uniqid()` + extension du nom de fichier client | partiellement (suffixe) | Migré (TEMPORARY) ; extension assainie `[a-z0-9]{1,8}` sinon `bin` ; bug corrigé : seul le dernier fichier temporaire était supprimé |
| `src/Plugin/Application/CommandHandlers/UninstallPluginCommandHandler.php` | 79 | `config.dirs.extensions` + nom du plugin (value object validé, pas de `..`), commande admin | indirectement (nom validé) | Migré (`removeDirectory`, EXTENSION, audité) ; `rrmdir` maison supprimé |
| `src/Presentation/RequestHandlers/Admin/Api/Plugins/InstallPluginRequestHandler.php` | 81 | `config.dirs.artifacts` + `uniqid().zip` (archive téléversée par un admin) | non (nom généré) | Migré (UPLOAD_ARTIFACT, audité) |
| `src/Presentation/RequestHandlers/Admin/Api/Plugins/InstallPluginRequestHandler.php` | 89 | `config.dirs.artifacts` + `uniqid().zip` (archive téléversée par un admin) | non (nom généré) | Migré (UPLOAD_ARTIFACT, audité) |
| `src/Presentation/RequestHandlers/Admin/Api/UpdateApi.php` | 86 | `sys_get_temp_dir()` + `uniqid().zip` (archive téléversée par un admin) | non (nom généré) | Migré (UPLOAD_ARTIFACT, audité) |
| `src/Presentation/RequestHandlers/Admin/Api/UpdateApi.php` | 94 | `sys_get_temp_dir()` + `uniqid().zip` (archive téléversée par un admin) | non (nom généré) | Migré (UPLOAD_ARTIFACT, audité) |
| `src/Presentation/RequestHandlers/Installation/EnvApi.php` | 36 | `config.dirs.root` + `/.env` (annulation de l'installateur) | non | Migré (INSTALLER, audité) ; seul `.env` à la racine est autorisé |
| `src/Presentation/RequestHandlers/Installation/SchemeApi.php` | 48 | `config.dirs.root` + `/.env` (annulation de l'installateur) | non | Migré (INSTALLER, audité) ; seul `.env` à la racine est autorisé |
| `src/Shared/Infrastructure/CacheManager.php` | 46 | itération de `config.dirs.cache` | non | Migré (`clearDirectory`, CACHE, conserve `.gitkeep`) |
| `src/Shared/Infrastructure/Documents/DocxGenerator.php` | 47 | `tempnam()` interne | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/DocxGenerator.php` | 69 | `tempnam()` interne | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/Templates/DocxOutputTemplateRenderer.php` | 67 | `tempnam()` interne (+ renommage d'extension) | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/Templates/DocxOutputTemplateRenderer.php` | 68 | `tempnam()` interne (+ renommage d'extension) | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/Templates/DocxOutputTemplateRenderer.php` | 81 | `tempnam()` interne (+ renommage d'extension) | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/Templates/PptxOutputTemplateRenderer.php` | 75 | `tempnam()` interne (+ renommage d'extension) | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/Templates/PptxOutputTemplateRenderer.php` | 88 | `tempnam()` interne (+ renommage d'extension) | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/Templates/XlsxOutputTemplateRenderer.php` | 43 | `tempnam()` interne (+ renommage d'extension) | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/Templates/XlsxOutputTemplateRenderer.php` | 44 | `tempnam()` interne (+ renommage d'extension) | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/Templates/XlsxOutputTemplateRenderer.php` | 209 | `tempnam()` interne (+ renommage d'extension) | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/XlsxGenerator.php` | 359 | `tempnam()` interne | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Documents/XlsxGenerator.php` | 379 | `tempnam()` interne | non | Migré (TEMPORARY) |
| `src/Shared/Infrastructure/Uploads/UploadPolicy.php` | 276 | `tempnam()` interne (copie d'analyse d'un upload) | non | Migré (TEMPORARY) |

Aucun chemin n'est construit à partir d'une entrée utilisateur brute. Les
seuls apports externes sont le nom d'un plugin (value object validé, saisi par
un administrateur) et l'extension d'un fichier image envoyé au service OpenAI,
désormais assainie.

## Fonction de suppression unique (US-024)

`Shared\Infrastructure\FileSystem\SafeFileRemover` est le seul code de
l'application qui appelle `unlink()` (et `rmdir()`), via
`FileRemovalPathResolver` :

- **liste blanche de racines** : répertoire temporaire système, `var/cache`,
  `extra/extensions`, `extra/artifacts` ; la racine du projet n'autorise que
  le fichier `.env` directement sous elle (annulation de l'installateur) ;
- **validation du nom** : chemin vide, octet NUL, segment `..`, chemin se
  terminant par un séparateur ou sans nom de fichier → `refused_traversal`,
  même si le chemin résoudrait à l'intérieur d'une racine ;
- **résolution `realpath()`** du répertoire parent : un lien symbolique dans
  la chaîne ne peut pas faire sortir d'une racine (`refused_outside_root`) ;
- **liens symboliques et répertoires refusés** pour `removeFile`
  (`refused_not_a_file`) ; dans `removeDirectory`, les liens sont supprimés
  en tant que liens, jamais suivis ;
- **fichier inexistant** : `missing`, sans erreur ; **échec système** :
  `failed`. Aucune méthode ne lève d'exception.

Périmètre workspace : aucune des 24 suppressions ne porte sur un fichier
appartenant à un workspace. Les fichiers des workspaces (uploads, bibliothèque,
modèles de sortie) sont supprimés via l'abstraction de stockage (`CdnInterface`,
`PrivateStorage`, Flysystem) derrière les `AccessControls` du module concerné,
jamais par `unlink()`. Les racines autorisées du service sont donc des zones
système, et le critère « fichier hors workspace » se traduit par « fichier hors
racine autorisée », couvert par les tests.

## Journalisation (US-025)

Chaque suppression produit un log structuré PSR-3 avec `purpose`, `outcome`,
`root`, `file` (chemin relatif à la racine), `actor_id` et `workspace_id` :

- refus et échecs : niveau `warning`, toujours ;
- suppressions sensibles réussies (archives téléversées, extensions, `.env`
  de l'installateur) : niveau `info` ;
- fichiers temporaires et cache réussis : silencieux (volume).

Les refus, les échecs et les suppressions sensibles sont aussi inscrits dans le
journal d'audit HMAC (`SecurityAuditTrail`, événement `file.delete`, résultat =
valeur de `FileRemovalOutcome`, sujet `file`, métadonnées `purpose` et `root`).
Le chemin absolu n'apparaît jamais dans l'audit. Un échec du journal d'audit ne
bloque pas la suppression : il est journalisé en `error`.

## Tests et rapport SAST (US-026)

`tests/Unit/Shared/SafeFileRemoverTest.php` (PHP 8.2) couvre : chemin valide,
fichier inexistant, six formes de traversée (`..` sortant, `..` restant à
l'intérieur, octet NUL, séparateur final, `.`, chemin vide), fichier hors
racine, fichier inexistant hors racine, lien symbolique vers l'extérieur,
répertoire parent symbolique, répertoire passé comme fichier, racine
restreinte au seul `.env`, suppression d'arborescence sans suivre les liens,
racine et répertoires externes non supprimables, vidage du cache avec
`.gitkeep` conservé, journalisation, audit (sur un `SecurityAuditTrail` réel en
SQLite) et audit défaillant.

| Semgrep `unlink-use` | Alertes | Fichiers |
| --- | ---: | ---: |
| Avant (28/09/2026, identique à l'audit) | 24 | 15 |
| Après | **1** | 1 |

L'alerte restante est `migrations/update/Version30200.php` : script de mise à
jour historique, hors `src/`, qui supprime un fichier source à chemin constant ;
justifiée, non migrée. Le code de `src/` porte quatre annotations
`nosemgrep`, chacune motivée par le commentaire qui la précède : une pour la
règle `unlink-use`, sur l'appel `unlink()` de `SafeFileRemover` (puits
contrôlé), et trois pour la règle `doctrine-dbal-dangerous-query`, sur des
requêtes assemblées à partir de fragments littéraux avec valeurs liées, dans
`PrivacyDataExporter`, `ListWorkFoldersRequestHandler` et
`PrivateStorageMigrationService` (US-027). La suite PHPUnit complète et le
gate de dette statique passent sans ajout de dette.
