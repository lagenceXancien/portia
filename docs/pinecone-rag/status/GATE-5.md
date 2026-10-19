# Gate 5 — État

Gate courante : 5 — interfaces administrateur et utilisateur

## Tickets terminés

- P5-ADMIN-01 : page produit de readiness, région, état global, consommation, coupe-circuit et diagnostics sans secret.
- P5-WS-01 : page workspace d'activation, import SharePoint explicite, état d'indexation, retrait, resynchronisation et recherche de test.
- P5-USER-01 : AX Brain est exposé comme outil Avatawork en lecture seule et restitue uniquement des sources locales autorisées.
- P5-HTTP-01 : handlers HTTP minces, tous orientés services applicatifs ; aucun appel Pinecone depuis la présentation.
- P5-DIAG-01 : les vues et réponses n'exposent ni clé, ni hôte, ni nom d'Assistant, ni identifiant fournisseur, ni URL signée.
- P5-VISUAL-QA-01 : parcours authentifié administrateur et AX Brain contre le backend local ; libellés fournisseur traduits, abstention lisible et commutateur du coupe-circuit remis en conformité avec la primitive Avatawork.

## En cours

- Aucun ticket Gate 5.

## HOLD

- Activation réelle de Pinecone et mesure de consommation fournisseur.

## Décisions restantes

- Choisir le plan Avatawork donnant accès à `search_workspace_knowledge`.
- Calibrer les seuils et libellés de consommation avec les mesures du pilote.
- Confirmer la résidence des fichiers Pinecone avant toute donnée client.

## Fichiers modifiés

- `src/Rag/Application/Services/RagControlPlaneService.php` et services de références opaques.
- repositories connexion, Assistant, document distant et usage.
- `src/Presentation/RequestHandlers/Admin/PineconeSettingsView.php`.
- `src/Presentation/RequestHandlers/App/Workspace/KnowledgeWorkspaceView.php`.
- `src/Presentation/RequestHandlers/Api/Rag/*`.
- `resources/views/templates/admin/settings/pinecone.twig`.
- `resources/views/templates/app/workspace/knowledge.twig`.
- `tests/Unit/Rag/RagControlPlaneServiceTest.php` (régressions de présentation et de commutateur).
- bootstrap/navigation RAG, options administrateur et configuration de plan.
- plugin `packages/avatawork/ax-brain` et tests de control plane.

## Migrations ajoutées

- Aucune ; `Version45400` reste la migration courante.

## Tests exécutés et résultats

- PHPUnit RAG et garde de template Alpine : 39 tests, 206 assertions, OK après le passage visuel.
- PHPCS : 88 fichiers RAG/handlers/plugin/support, OK.
- PHPStan du périmètre RAG/handlers/plugin/support : OK.
- Installation SQLite fraîche jusqu'à `Version45400` : OK.
- Cache applicatif : 592 routes, 112 mappings Doctrine et 288 templates Twig compilés, OK.
- Build Vite : OK hors sandbox ; avertissements CSS et taille de chunks préexistants.
- Navigation HTTP non authentifiée : redirection vers login confirmée dans le Navigateur intégré.
- Parcours authentifié Chrome : cockpit produit, métriques, HOLD, état de l'Assistant et abstention AX Brain vérifiés contre le backend local ; aucun secret ou identifiant fournisseur affiché.
- MySQL local : migration `Version45400` appliquée, 111/111 migrations, aucune migration nouvelle.

## Risques résiduels

- La consommation affichée provient de métriques locales et doit être rapprochée de la facture Pinecone réelle.
- Les alertes PHPMD de maintenabilité relevées en Gate 4 restent à trier avant pilote.
- Les tests simulés ne prouvent ni résidence, ni quota, ni suppression fournisseur.

## Prochaine action

Finaliser la réconciliation asynchrone, les tests de sécurité/cycle de vie, le jeu TEVV, OpenAPI et les runbooks d'exploitation.

Décision : **GO vers Gate 6 pour l'implémentation locale avec fake. HOLD pilote et production.**
