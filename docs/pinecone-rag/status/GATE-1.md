# Gate 1 — État

Gate courante : 1 — domaine, configuration et persistance

## Tickets terminés

- P1-DOM-01 : connexion fournisseur par workspace, région, statut, feature flags et circuit breaker durable.
- P1-DOM-02 : binding Assistant unique par workspace, identifiant distant et data host serveur.
- P1-DOM-03 : document distant lié à la provenance et au binding SharePoint, avec eTag, SHA-256, version, ACL et classification.
- P1-DOM-04 : opération distante idempotente, reprise, résultat ambigu et erreur assainie.
- P1-DOM-05 : métriques d'ingestion, contexte et stockage par workspace.
- P1-DB-01/P1-DB-02 : migrations jumelles MySQL/SQLite `Version45400`.
- P1-SEC-01 : clé Pinecone exclusivement fournie par l'environnement serveur ; aucune colonne de clé en base.

## En cours

- Aucun ticket Gate 1.

## HOLD

- Exécution MySQL réelle : service local indisponible (`SQLSTATE[HY000] [2002]`).
- Clé API réelle et activation globale : action utilisateur, non requise pour les tests au fake.

## Décisions restantes

- Confirmer contractuellement région/résidence et autoriser éventuellement les classifications `confidential`/`critical`.
- Fixer les seuils d'ouverture du circuit et la fenêtre de reprise en exploitation.

## Fichiers modifiés

- `src/Rag/Domain/Entities/*`, `ValueObjects/*`, `Repositories/*`.
- `src/Rag/Infrastructure/Repositories/*`, `Pinecone/EnvironmentPineconeCredentialProvider.php`, `RagModuleBootstrapper.php`.
- `.env.example`, `config/bootstrappers.php`, `scripts/verify-fresh-sqlite.php`.
- `tests/Unit/Rag/*`.

## Migrations ajoutées

- `migrations/mysql/Version45400.php`.
- `migrations/sqlite/Version45400.php`.

## Tests exécutés et résultats

- Syntaxe PHP : OK.
- PHPCS `src/Rag` et tests : OK.
- PHPStan `src/Rag` et tests : OK.
- PHPUnit RAG : 3 tests, 29 assertions, OK.
- Installation SQLite fraîche jusqu'à `Version45400` : OK, cinq tables RAG vérifiées.
- Parité structurelle MySQL/SQLite et absence de colonne `api_key` : OK.
- MySQL réel : HOLD, serveur local indisponible ; migration syntaxiquement valide.
- Validation ORM CLI : bloquée par un défaut DI Microsoft préexistant dans `MicrosoftModuleBootstrapper`, sans modification de ce travail ; l'installation SQLite applicative reste OK.
- Build Vite : OK avec avertissements CSS/chunks préexistants.

## Risques résiduels

- Le data host Pinecone est persisté côté serveur et doit être validé/pinné par l'adaptateur avant usage.
- L'activation des contenus sensibles doit rester impossible avant les gates contractuelles.
- Les coûts restent des quantités mesurées, pas des montants, tant que la grille contractuelle et les volumes ne sont pas validés DAF.

## Prochaine action

Implémenter le transport HTTP Pinecone, l'allowlist d'hôtes, la résilience, la Context API, les opérations et le fake strict.

Décision : **GO vers Gate 2 pour l'implémentation locale avec fake. HOLD pilote et production.**
