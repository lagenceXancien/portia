# Gate 2 — État

Gate courante : 2 — adaptateur Pinecone

## Tickets terminés

- P2-HTTP-01 : transport Symfony sans SDK, timeouts explicites, redirections désactivées et debug expurgé.
- P2-ASSIST-01 : résolution paginée puis création d'un Assistant API `2026-04` dans la région demandée.
- P2-FILE-01 : upsert `PUT` stable et suppression asynchrone, métadonnées plates limitées à 16 Kio.
- P2-OPS-01 : description et listing borné des opérations ; statuts et erreurs normalisés.
- P2-CTX-01 : Context API principale, multimodal/binaire désactivés et URL signée éliminée.
- P2-RES-01 : `Retry-After`, backoff exponentiel avec jitter, timeouts et quotas/429 normalisés.
- P2-CB-01 : circuit breaker workspace-scoped adossé à l'état persistant de Gate 1.
- P2-FAKE-01 : fake strict de test refusant workspace, Assistant ou scope inattendu.

## En cours

- Aucun ticket Gate 2.

## HOLD

- Appels réels Pinecone : aucune clé/ressource n'a été créée ; tests au transport/fake uniquement.
- Validation contractuelle de la résidence, du DPA, de la rétention et de la suppression.

## Décisions restantes

- Confirmer les seuils opérationnels de circuit breaker et de pagination pour les volumes réels.
- Confirmer la région effective et l'hôte data retourné par un Assistant réel avant pinning en pilote.

## Fichiers modifiés

- `src/Rag/Infrastructure/Pinecone/*` et `RagModuleBootstrapper.php`.
- `tests/Support/*Pinecone*`, `tests/Unit/Rag/PineconeAdapterTest.php`.

## Migrations ajoutées

- Aucune à Gate 2 ; `Version45400` reste la migration courante.

## Tests exécutés et résultats

- Syntaxe PHP, PHPCS et PHPStan : OK.
- PHPUnit RAG : 7 tests, 39 assertions, OK.
- Cas Gate 2 : `Retry-After` 429, résultat ambigu, filtre workspace/documents/ACL, suppression signed URL, allowlist anti-host lookalike/userinfo.
- Installation SQLite fraîche `Version45400` : OK.
- MySQL : N/A sans nouvelle migration ; exécution réelle toujours HOLD.
- Build Vite : OK avec avertissements CSS/chunks préexistants.

## Risques résiduels

- Un POST de création ambigu doit être réconcilié par relisting avant toute nouvelle tentative métier.
- Les opérations fournisseur ne remplacent jamais leur copie locale.
- Les métadonnées immuables nécessitent un remplacement du fichier lors de tout changement.
- Les tests ne prouvent ni disponibilité, ni quotas réels, ni résidence.

## Prochaine action

Brancher exclusivement le service d'import SharePoint Avatawork au service d'ingestion RAG, avec références opaques, déduplication et provenance locale.

Décision : **GO vers Gate 3 pour l'intégration locale avec fake. HOLD pilote et production.**
