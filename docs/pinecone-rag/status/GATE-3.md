# Gate 3 — État

Gate courante : 3 — import SharePoint vers Pinecone

## Tickets terminés

- P3-SP-01 : le pipeline d'import explicite existant appelle le service RAG managé après Graph, validation et persistance locale.
- P3-DEDUP-01 : déduplication par workspace, binding, item, eTag, SHA-256, version et version ACL.
- P3-META-01 : métadonnées Pinecone opaques et minimales ; aucun identifiant Microsoft brut.
- P3-LIFE-01 : retrait, source manquante, source modifiée et remplacement de métadonnées conservés dans l'état local.
- P3-CONV-01 : formats natifs bornés et conversion texte contrôlée pour les autres formats.

## En cours

- La réconciliation périodique des opérations asynchrones sera finalisée en Gate 6.

## HOLD

- Appels Pinecone réels, corpus et classifications sensibles.
- Validation MySQL réelle : serveur local indisponible.

## Décisions restantes

- Fixer la fréquence de réconciliation et les objectifs de fraîcheur à partir des volumes du pilote.
- Confirmer les formats acceptables et les règles de conversion avec le DPO/RSSI.

## Fichiers modifiés

- `src/Rag/Application/Services/ManagedRagIngestionService.php`.
- `src/Rag/Application/Services/OpaqueRagReferenceService.php`.
- `src/Rag/Domain/Entities/RagRemoteDocumentEntity.php`.
- `src/Microsoft/Application/Import/SharePointRagIngestionService.php`.
- `src/Microsoft/Application/Import/SharePointImportService.php`.
- `tests/Unit/Rag/ManagedRagIngestionServiceTest.php`.

## Migrations ajoutées

- Aucune ; `Version45400` reste la migration courante.

## Tests exécutés et résultats

- PHPCS et PHPStan : OK.
- PHPUnit RAG : 8 tests, 48 assertions, OK.
- PHPUnit import Microsoft ciblé : 4 tests, 18 assertions, OK.
- Installation SQLite fraîche `Version45400` : OK.
- MySQL réel : HOLD, serveur local indisponible ; aucune nouvelle migration.
- Build Vite : OK avec avertissements CSS/chunks préexistants.

## Risques résiduels

- La fin d'une opération d'indexation doit encore être réconciliée sans intervention.
- Le comportement réel en cas de déplacement inter-drive dépendra des réponses Graph du corpus pilote.
- Le fake ne prouve ni quota, ni résidence, ni suppression effective chez Pinecone.

## Prochaine action

Implémenter une retrieval fail-closed, revalider chaque résultat et exposer AX Brain comme plugin en lecture seule.

Décision : **GO vers Gate 4 pour l'implémentation locale avec fake. HOLD pilote et production.**
