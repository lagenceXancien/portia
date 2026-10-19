# Gate 4 — État

Gate courante : 4 — retrieval sécurisée et plugin AX Brain

## Tickets terminés

- P4-AUTH-01 : l'utilisateur, le workspace, les imports et les dossiers SharePoint sont contrôlés par les ACL Avatawork.
- P4-FILTER-01 : `RagRetrievalScope` rend impossible une requête sans référence workspace, documents et version ACL.
- P4-VERIFY-01 : Assistant, workspace, tenant, binding, document, version, ACL et classification sont revalidés après Pinecone.
- P4-CITE-01 : les citations viennent uniquement de la provenance SharePoint locale autorisée.
- P4-PLUGIN-01 : paquet `avatawork/ax-brain` et outil en lecture seule `search_workspace_knowledge`.
- P4-ABSTAIN-01 : abstention si configuration, Assistant, ACL, source ou score sont insuffisants.

## En cours

- Aucun ticket Gate 4.

## HOLD

- Exécution avec un Assistant et une clé Pinecone réels.
- Activation du droit de forfait `search_workspace_knowledge` et de la configuration workspace en interface.

## Décisions restantes

- Calibrer `PINECONE_MIN_SCORE` sur le jeu de référence plutôt que sur le fake.
- Décider si le pilote expose AX Brain à tous les plans ou à un plan dédié.

## Fichiers modifiés

- `src/Rag/Application/Contracts/WorkspaceKnowledge*` et `RagDocumentAccessPolicyInterface.php`.
- `src/Rag/Application/Security/AvataworkRagDocumentAccessPolicy.php`.
- `src/Rag/Application/Services/WorkspaceKnowledgeRetrievalService.php`.
- repository de documents RAG et bootstrap RAG.
- `packages/avatawork/ax-brain/*`, `composer.json`, `composer.lock`.
- `src/Billing/Domain/ValueObjects/PlanConfig.php`, `.env.example`.
- tests RAG et fake Pinecone.

## Migrations ajoutées

- Aucune ; `Version45400` reste la migration courante.

## Tests exécutés et résultats

- PHPUnit RAG : 17 tests, 75 assertions, OK.
- Isolation workspace/tenant, mauvais Assistant, filtre absent, résultat hors scope, ACL absente et révocation en session : OK au fake.
- Prompt injection documentaire conservée comme donnée marquée non fiable ; citations locales et absence d'identifiant/URL Pinecone : OK.
- PHPUnit import Microsoft ciblé : 4 tests, 18 assertions, OK.
- PHPCS et PHPStan du module/plugin : OK.
- PHPMD du module RAG : exécuté, 52 alertes de maintenabilité (couplage, complexité et conventions de nommage), sans erreur de type ; dette à réduire avant pilote.
- Composer validate : OK ; plugin local installé.
- Installation SQLite fraîche `Version45400` : OK.
- MySQL réel : HOLD, serveur local indisponible ; aucune nouvelle migration.
- Build Vite : OK hors sandbox ; avertissements CSS/chunks préexistants.

## Risques résiduels

- La révocation simultanée est revalidée deux fois, mais sa preuve réelle dépend du synchroniseur Microsoft et des transactions de production.
- Le seuil de suffisance n'est pas calibré sans corpus réel.
- Les tests simulés ne prouvent ni latence, ni coût, ni absence de fuite du fournisseur réel.
- Les alertes PHPMD doivent être triées/refactorées avant revue pilote.

## Prochaine action

Ajouter les interfaces produit, workspace et utilisateur via des services applicatifs et handlers minces.

Décision : **GO vers Gate 5 pour l'implémentation locale avec fake. HOLD pilote et production.**
