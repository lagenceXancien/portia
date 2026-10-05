# US-027 à US-030 — Construction des requêtes SQL

Date : 2026-09-28. Outils : Semgrep 1.172.0, jeu de règles `r/php` (47 règles,
dont `php.doctrine.security.audit.doctrine-dbal-dangerous-query`), PHPUnit
sur PHP 8.2.

## Ce que détecte réellement la règle DBAL

La règle `doctrine-dbal-dangerous-query` est purement syntaxique : elle
signale tout appel `executeQuery()`, `prepare()` ou `createQuery()` dont le
premier argument n'est pas un littéral de chaîne, que la requête soit
dangereuse ou non. Elle ne couvre pas `fetchAllAssociative()`, `fetchOne()`
ni `executeStatement()`. Les trois alertes de l'audit sont donc les trois
seuls appels `executeQuery()` du code à recevoir une requête assemblée ; la
revue globale ci-dessous porte sur toutes les concaténations, quelle que soit
la méthode appelée.

## Les trois sites cités par l'audit

| Story | Fichier | Constat | Correction |
| --- | --- | --- | --- |
| US-027 | `src/File/Infrastructure/PrivateStorageMigrationService.php` | `LIMIT {$queryLimit}` interpolé (entier calculé, borné 1–1000) | `LIMIT :query_limit` lié en `ParameterType::INTEGER`. Tests : lot normal, 0, négatif, `PHP_INT_MAX`, curseur hostile lié en binaire. |
| US-028 | `src/Presentation/RequestHandlers/Api/WorkFolders/ListWorkFoldersRequestHandler.php` | nom de table injecté par `sprintf` depuis une liste de 4 tables codée en dur | `sprintf` supprimé : quatre requêtes littérales derrière `lastActivitySql()` et la constante `ACTIVITY_TABLES` ; tout autre nom lève une exception. Test de non-régression sur les 4 tables, un nom étranger, une tentative d'injection, une variante de casse. |
| US-029 | `src/User/Infrastructure/Privacy/PrivacyDataExporter.php` | identifiants concaténés | Prouvé : tables et colonnes viennent de la constante privée `CATEGORIES`, filtrées par introspection du schéma, citées par `quoteIdentifier()` ; la clause `WHERE` est un littéral par périmètre ; les valeurs sont liées. Assemblage isolé dans `selectSql()` et testé : un identifiant hostile `weird"name` devient `"weird""name"`, une valeur hostile (`'; DROP TABLE ...`) est exportée telle quelle sans effet, un périmètre inconnu lève une exception. |

Les trois appels `executeQuery()` portent une annotation `nosemgrep` avec
leur justification en commentaire, comme le prévoit la fiche US-028.

## Revue globale des concaténations (US-030)

Recherche de toute chaîne contenant un mot-clé SQL et une variable
interpolée, concaténée ou formatée, dans `src/` :

| Fichier | Fragment non littéral | Origine | Verdict |
| --- | --- | --- | --- |
| `Workspace/Infrastructure/Security/ByokMigrationService.php` | `$condition`, `{$prefix}_api_key`, `LIMIT ' . $batchSize` | constante privée `PROVIDERS` (préfixes de colonnes), entier typé borné 1–500, valeurs liées | Justifié |
| `User/Infrastructure/Privacy/PrivacyErasureStepCoordinator.php` | `LIMIT ' . $limit` | entier typé borné 1–100, valeurs liées | Justifié |
| `User/Infrastructure/Privacy/PrivacyInventoryService.php` | identifiants de tables et colonnes | introspection du schéma (clés étrangères vers `file`), cités par `quoteIdentifier()` | **Corrigé** : une colonne introspectée n'était pas citée (ligne 168), elle l'est désormais |
| `User/Infrastructure/Privacy/PrivacyDatabaseEraser.php` | tables citées, `$where` | définitions internes, valeurs liées | Justifié |
| `User/Infrastructure/Privacy/PrivacyAssetRevalidator.php` | table citée, `$where` | définitions internes, valeurs liées | Justifié |
| `Cron/Infrastructure/Listeners/ReleaseExpiredCreditReservations.php` | `{$clamp}` | `MAX` ou `GREATEST` selon la plateforme détectée | Justifié |
| `Shared/Infrastructure/Audit/SecurityAuditTrail.php` | `' . $lock` | `' FOR UPDATE'` ou vide selon la plateforme | Justifié |

Aucune valeur fournie par un utilisateur n'entre dans une chaîne SQL. Les
identifiants dynamiques proviennent tous de constantes internes ou de
l'introspection du schéma, et sont cités ; les entiers interpolés sont typés
et bornés.

## Rapport Semgrep

| Jeu de règles | Avant | Après |
| --- | ---: | ---: |
| `doctrine-dbal-dangerous-query` | 3 | **0** : les trois appels restants, requêtes assemblées à partir de fragments littéraux avec valeurs liées, portent une annotation `nosemgrep` motivée (`PrivacyDataExporter`, `ListWorkFoldersRequestHandler`, `PrivateStorageMigrationService`) |
| `weak-crypto` | 11 | 11 |
| Gate CI (`r/php.doctrine.security` + `r/php.lang.security` hors `weak-crypto`) | — | **0 alerte** |

Un job `sast-semgrep` est ajouté à la CI : rapport complet `r/php` archivé
en artefact, et gate bloquant sur les règles Doctrine et `php.lang.security`.
La règle `weak-crypto` est exclue du gate avec justification : ses
11 alertes concernent `md5`/`sha1` employés comme empreintes non secrètes
(Gravatar, ETag, clés de cache). Elles sont inventoriées ici pour une revue
ultérieure, hors périmètre SQL :

| Fichier | Ligne |
| --- | ---: |
| `src/Ai/Application/Services/EditorReviewStateService.php` | 129 |
| `src/Presentation/RequestHandlers/Admin/Api/Reports/DatasetApi.php` | 127 |
| `src/Presentation/RequestHandlers/Api/PublicClientPresentationCommentRequestHandler.php` | 173 |
| `src/Presentation/RequestHandlers/Api/PublicClientPresentationCommentRequestHandler.php` | 189 |
| `src/Presentation/Resources/Admin/Api/UserResource.php` | 38 |
| `src/Presentation/Resources/Api/AuthorResource.php` | 33 |
| `src/Presentation/Resources/Api/UserResource.php` | 39 |
| `src/Presentation/Resources/Api/UserResource.php` | 95 |
| `src/Presentation/Resources/Api/VisualStudioTemplateResource.php` | 67 |
| `src/User/Domain/ValueObjects/ApiKey.php` | 33 |
| `src/WorkFolder/Application/Services/WorkFolderContextBuilder.php` | 221 |
