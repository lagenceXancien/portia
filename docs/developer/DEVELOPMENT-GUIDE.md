# Guide de développement et de maintenance

## 1. Avant de modifier le dépôt

1. Lire `README.md`, `CONTRIBUTING.md` et `docs/GIT_WORKFLOW.md`.
2. Installer les hooks : `git config core.hooksPath .githooks`.
3. Créer une branche courte depuis `main` à jour.
4. Vérifier l'état initial avec `git status` et les tests pertinents.
5. Identifier le module propriétaire de la règle avant d'éditer Presentation.

`main` est la branche stable. Le hook local bloque les pushs directs ; le chemin normal est branche, commit, push et Pull Request.

## 2. Principes de conception

- Placer les invariants dans Domain, l'orchestration dans Application, les adaptateurs dans Infrastructure et HTTP/UI dans Presentation.
- Préférer un value object à une chaîne sans sémantique pour les identifiants, états et valeurs contraintes.
- Faire dépendre le métier d'interfaces, pas d'un SDK fournisseur.
- Utiliser les repositories et AccessControls existants ; un identifiant ou un filtre UI ne protège pas une ressource.
- Conserver l'isolation workspace dans tous les chemins, y compris recherche, export, cron et webhook.
- Ne pas lire/écrire une option secrète sans son codec.
- Prévoir le comportement en cas de retry avant d'ajouter un effet externe.
- Maintenir MySQL et SQLite lorsque le domaine est supporté dans les deux environnements.

## 3. Ajouter une capacité métier

### 3.1 Choisir le module

Rechercher d'abord le vocabulaire dans `src/`. Étendre un module existant si l'agrégat lui appartient. Un nouveau module est justifié lorsqu'il possède :

- son propre langage métier ;
- ses entités ou règles ;
- un cycle de vie distinct ;
- des dépendances clairement séparables.

La commande de génération de module visible dans la console peut fournir un squelette, mais il faut comparer sa sortie aux modules récents avant usage.

### 3.2 Flux recommandé

1. Définir entité/value object et invariants.
2. Définir les ports de repository/service nécessaires.
3. Implémenter le cas d'usage Application.
4. Implémenter les adaptateurs Infrastructure.
5. Enregistrer services et listeners dans le bootstrap du module.
6. Ajouter handler et resource Presentation.
7. Ajouter migrations et tests.
8. Mettre à jour OpenAPI et documentation.

Ne pas commencer par un handler qui modifie directement une entité chargée globalement : cela mélange validation HTTP, règle métier, isolation tenant et persistance.

## 4. Routes et API

Les routes sont déclarées par attributs sur les handlers de `src/Presentation/RequestHandlers/`. Les réponses JSON dédiées utilisent les resources de `src/Presentation/Resources/Api/`.

Pour une nouvelle route :

- choisir le groupe web, API utilisateur, admin, public ou webhook ;
- appliquer le middleware d'authentification approprié ;
- connecter l'AccessControl de la ressource ;
- valider et normaliser toutes les entrées ;
- borner pagination, tailles et types ;
- éviter d'exposer entité Doctrine, metadata interne ou secret ;
- retourner un code HTTP cohérent ;
- documenter les erreurs ;
- mettre à jour le bon contrat OpenAPI.

Vérification de synchronisation :

```bash
php bin/sync-openapi-routes.php --check
```

Authentification API standard : `X-Api-Key`, avec `X-Workspace-Id` optionnel et vérifié. Ne créer un mécanisme parallèle que pour une frontière qui l'exige réellement, comme un webhook signé ou un partage public limité.

## 5. Doctrine et migrations

Les mappings utilisent les attributs PHP. Pour une évolution :

- vérifier la convention d'identifiant UUID/binaire ;
- ajouter index pour les recherches tenant + état/date ;
- choisir nullabilité et default compatibles avec les données existantes ;
- séparer migration de structure et backfill coûteux si nécessaire ;
- produire les migrations MySQL et SQLite ;
- ne pas exécuter `schema:update --force` en production.

Tests minimaux : base fraîche, upgrade, rollback documenté et requête avec isolation tenant. Voir `DATA-AND-PERSISTENCE.md`.

## 6. Front-end

### 6.1 Choisir la bonne technologie

- Twig : structure initiale et rendu serveur.
- Alpine.js : état et interactions locales.
- module lazy/custom element : expérience riche isolée réutilisable.
- React : surface graphique complexe déjà dans cet écosystème, notamment Visual Studio.
- Editor.js : documents composés de blocs.

Éviter d'introduire une seconde implémentation du même état entre Twig, Alpine et React. Définir un propriétaire et un contrat de données.

### 6.2 Assets

Entrées et bundling sont définis dans `vite.config.js`. Les sources sont sous `resources/assets/`; les sorties sont générées dans `public/` et référencées par manifest.

```bash
npm run dev
npm run test:unit
npm run build
```

Un changement de bundle doit être vérifié avec HMR et avec les assets compilés. Tester les pages publiques séparément : elles peuvent utiliser une entrée Vite différente de l'application authentifiée.

### 6.3 Éditeur et Presenter

Les documents structurés utilisent Editor.js et des blocs spécialisés. Lorsqu'un type de contenu doit être réutilisé dans Presenter :

- conserver une représentation structurée, pas une capture ou une carte aplatie ;
- rendre nativement les blocs textuels compatibles ;
- traiter les types non rendables comme pièces jointes avec metadata sûre ;
- vérifier droits d'accès au moment de la composition **et** du partage public ;
- supprimer les champs secrets de la resource publique ;
- préserver undo/redo et sérialisation déterministe.

## 7. Traductions

Les catalogues sont sous `locale/` et la console propose une extraction des chaînes. Une nouvelle chaîne UI doit :

- utiliser le mécanisme de traduction existant ;
- éviter la concaténation qui casse la grammaire ;
- être extraite dans le catalogue ;
- être vérifiée au moins en français et dans la langue source ;
- conserver placeholders et pluriels.

Ne pas coder un libellé uniquement dans JavaScript si la même action existe dans Twig sans partager la traduction.

## 8. Ajouter ou modifier un fournisseur IA

Checklist :

1. Implémenter l'interface d'adaptateur appropriée.
2. Enregistrer le service dans `AiServiceFactory`/bootstrap.
3. Ajouter le fournisseur et ses capacités au registre versionné.
4. Déclarer les secrets via options chiffrées et éventuellement BYOK.
5. Appliquer politique URL, timeouts, taille et retry.
6. Normaliser erreurs et résultats en objets métier.
7. Réserver/consommer/libérer les crédits de manière idempotente.
8. Si asynchrone, définir polling, webhook signé, cron et timeout d'échec.
9. Assainir asset/SVG/document distant avant exposition.
10. Ajouter tests de routage de modèle et QA spécifique.

Ne jamais ajouter une clé provider dans `config/registry/base.json`, un test, une fixture ou une URL d'exemple.

## 9. Ajouter une intégration OAuth ou paiement

### OAuth

- transaction courte et consommable une fois ;
- state/nonce liés au provider et au redirect ;
- callback HTTPS exact ;
- scopes minimaux ;
- preuve d'e-mail conforme au contrat ;
- règles explicites de liaison/fusion de compte ;
- secrets séparés par environnement.

### Paiement

- montants/devise issus de l'état serveur ;
- signature sur corps brut ;
- idempotence par événement/opération ;
- mapping explicite des états ;
- sandbox et live strictement séparés ;
- snapshots des conditions commerciales ;
- gestion des événements hors ordre et retries.

## 10. Tâches de fond

Les listeners `CronEvent` doivent :

- être idempotents ;
- borner la quantité de travail par run ;
- tolérer un run manqué ou concurrent ;
- verrouiller ou revérifier l'état avant mutation ;
- conserver un heartbeat/état observable ;
- ne pas bloquer toutes les autres tâches sur une erreur fournisseur ;
- nettoyer les réservations et fichiers temporaires.

Une tâche dangereuse ou irréversible doit offrir dry-run/garde/attestation selon le risque.

## 11. Tests

### PHP

Le dépôt utilise PHPUnit 9.6. L'inventaire comporte environ 237 fichiers de tests unitaires, complétés par support et E2E.

```bash
composer unit-test
composer phpstan
composer phpcs
composer phpmd
composer analyse
```

`composer analyse` agrège PHPStan, PHPCS, PHMD et PHPUnit. PHPStan est au niveau 5 avec certaines exclusions historiques, notamment une partie de Presentation. Une exclusion n'autorise pas à augmenter la dette.

Vérifications ciblées :

```bash
composer qa:uploads
composer qa:sqlite
```

Tests d'intégration sur MySQL (base vide et migrée, variables `DB_*` renseignées) :

```bash
php bin/console migrations:migrate --no-interaction
php vendor/bin/phpunit --configuration phpunit.mysql.xml
```

Ces tests ne font pas partie de `composer unit-test`. La CI les exécute dans le job `mysql-integration`, sur la même image MySQL que la production. Voir [docs/infrastructure/DATABASE.md](../infrastructure/DATABASE.md).

### JavaScript

```bash
npm run test:unit
npm run test:e2e
npm run test:smoke:promptkit
npm run test:e2e:chat:required
```

Vitest couvre les tests JS ; Playwright couvre les parcours E2E. Les tests requis peuvent nécessiter un serveur et des credentials de test isolés.

### QA spécialisée

```bash
npm run qa:falai
npm run qa:falai:audit
npm run qa:visual-studio:models
npm run qa:static-debt
npm run qa:supply-chain
npm run sbom:generate
npm run sbom:validate
```

Le static debt gate vise à empêcher les régressions mesurables, pas à déclarer la dette inexistante.

## 12. CI

Les workflows GitHub répartissent le contrôle en quatre familles :

- qualité PHP ;
- qualité/build front-end ;
- audit de dépendances et SBOM ;
- scan de secrets Gitleaks sur l'historique.

La CI utilise Composer avec lockfile, `npm ci`, Vitest, Vite, audits et vérificateur de supply chain. Les actions sont épinglées et les artefacts de nomenclature logicielle sont déterministes.

Un succès local ne remplace pas la CI : les versions, extensions et règles de casse peuvent différer. Un succès CI ne remplace pas le smoke test avec une configuration de production réaliste.

## 13. Sécurité dans la revue de code

Vérifier systématiquement :

- authentification et type de credential ;
- AccessControl tenant-scoped ;
- CSRF/origine ou signature alternative ;
- validation, encodage de sortie et taille ;
- SSRF et redirects pour toute URL ;
- secrets dans options, logs, exceptions et fixtures ;
- idempotence des webhooks et cron ;
- uploads, MIME et stockage privé ;
- migrations et politique de suppression ;
- coût/crédits des appels IA ;
- feature gate et comportement fail-closed.

Utiliser `docs/developer/SECURITY.md` comme checklist étendue.

## 14. Observabilité et erreurs

Une erreur utile en production doit fournir :

- identifiant de corrélation/job ;
- module et opération ;
- code d'erreur fournisseur normalisé ;
- workspace/utilisateur pseudonymisé si nécessaire ;
- état de retry/compensation ;
- aucune donnée secrète ou payload complet.

Le message utilisateur doit rester actionnable sans révéler chemin, stack trace, SQL ou configuration. Les diagnostics détaillés restent dans les logs privés avec rétention bornée.

## 15. Documentation attendue avec un changement

Mettre à jour selon le périmètre :

- `docs/openapi.json` ou `docs/admin-openapi.json` pour une API ;
- `docs/developer/ARCHITECTURE.md` pour un module/flux structurant ;
- `CONFIGURATION-AND-INTEGRATIONS.md` pour une variable ou clé ;
- `SECURITY.md` pour un contrôle, garde ou responsabilité ;
- `INSTALLATION.md` pour un prérequis, service ou étape de déploiement ;
- `DATA-AND-PERSISTENCE.md` pour une nouvelle classe de stockage/rétention ;
- `PRESET_OUTPUT_TEMPLATES.md` pour un contrat de preset.

Documenter le **pourquoi**, l'invariant et le chemin d'exploitation, pas chaque ligne d'implémentation.

## 16. Artefacts générés

Ne pas éditer ou commiter comme source :

- bundles Vite/chunks générés ;
- caches/logs sous `var/` ;
- rapports et couverture ;
- registre IA consolidé ignoré ;
- SBOM temporaire sauf décision de release ;
- copies de déploiement `public_html/` ;
- dépendances `vendor/` et `node_modules/`.

La source du front est `resources/assets/`; la source des packages est `packages/`; les migrations sont la source de l'évolution du schéma.

## 17. Revue d'une Pull Request

### Fonctionnel

- Le besoin est démontré et le comportement d'erreur défini.
- Le bon module possède la règle.
- Les états partiels/retries sont gérés.

### Données et sécurité

- Isolation tenant et rôles testés.
- Aucun secret/PII exposé.
- Migrations et rétention cohérentes.
- Entrées externes validées.

### Technique

- Tests ciblés et build réussis.
- Dette statique non augmentée.
- OpenAPI synchronisé.
- Logs observables sans fuite.
- Pas d'artefact généré accidentel.

### Livraison

- Variables, clés et feature gates documentés.
- Migration/rollback connus.
- Cron/webhook/worker surveillé si nécessaire.
- Documentation développeur à jour.

## 18. Carte de recherche rapide

```bash
# Trouver une route
rg "Route\(" src/Presentation

# Trouver un agrégat ou repository
rg "class .*Entity|interface .*Repository" src

# Trouver l'enregistrement d'un service
rg "Bootstrapper|ServiceFactory|register" config src/<Module>

# Trouver une option ou un secret
rg "api_key|client_secret|webhook_secret" src packages

# Trouver les deux migrations liées
rg "nom_de_table|nom_de_colonne" migrations/mysql migrations/sqlite

# Trouver les tests d'un module
rg --files tests | rg "Module|Feature"
```

Utiliser `rg --files` puis `rg` avant de parcourir manuellement : la base est assez large pour qu'une recherche par symbole soit plus fiable qu'une navigation au hasard.
