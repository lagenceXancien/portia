# Guide développeur — Pinecone Assistant et AX Brain

## Architecture

Le module `Rag` est le seul module qui connaît un fournisseur RAG. Les contrats sont sous `src/Rag/Application/Contracts`; l'adaptateur Pinecone HTTP est sous `src/Rag/Infrastructure/Pinecone`. `Microsoft` publie uniquement des imports SharePoint explicites et validés vers `ManagedRagIngestionService`. Les handlers HTTP et le plugin AX Brain appellent les services Application, jamais Pinecone.

Le flux de retrieval est fail-closed : authentification Avatawork, workspace, ACL locale, calcul des imports autorisés, `RagRetrievalScope` non vide, Context API, puis revalidation locale de chaque passage et création des citations depuis la provenance Avatawork. Le texte récupéré porte toujours `untrusted_external_content=true`.

## Configuration serveur

Les exemples sont documentés dans `.env.example`. Les valeurs principales sont :

- `PINECONE_GLOBAL_ENABLED=false` : coupe-circuit d'environnement ; laisser à `false` avant validation du pilote ;
- `PINECONE_API_VERSION=2026-04` : contrat figé et contrôlé par l'adaptateur ;
- `PINECONE_REGION=eu` : région demandée, sans preuve suffisante de résidence des fichiers ;
- clé API et clé de référence : saisies dans Admin › Paramètres › Pinecone et enregistrées chiffrées (trousseau BYOK) dans les options `pinecone.api_key` et `pinecone.reference_key` ; jamais transmises au navigateur. `PINECONE_API_KEY` et `PINECONE_REFERENCE_KEY` ne servent plus que de repli (mise à jour du 02/10/2026) ;
- la clé de référence pseudonymise workspace, tenant, binding et document : la changer change toutes les références opaques ;
- `PINECONE_CONTEXT_TOP_K` (12, de 1 à 64) et `PINECONE_CONTEXT_SNIPPET_SIZE` (2048, de 512 à 8192) : taille de chaque recherche, donc sa consommation de tokens de contexte (voir `ADMIN-GUIDE.md`, dimensionnement du plan) ;
- timeouts/retries/seuil de score : bornés par les variables `PINECONE_*` documentées.

L'activation opérateur est enregistrée dans l'option `pinecone.is_enabled`. L'activation d'un workspace est locale dans `rag_workspace_connection`. Les trois niveaux — environnement, opérateur, workspace — doivent autoriser l'appel.

## Persistance et tâches de fond

`Version45400` existe en variantes MySQL et SQLite et crée les connexions, bindings Assistant, documents distants, opérations et métriques, tous liés à un workspace. Aucun secret Pinecone n'est stocké dans ces tables.

Le cron appelle `ProcessManagedRagOperations`. Une opération avec identifiant est décrite directement. Un `UNKNOWN_OUTCOME` sans identifiant est recherché dans au plus 3 pages/100 opérations, par `provider_file_id` opaque et type compatible. Les états incomplets sont replanifiés après 30 secondes. Une complétion enregistre les unités d'ingestion exactement une fois.

Avant une suppression locale de workspace, `WorkspaceDeletingEvent` demande la suppression de l'Assistant. Une erreur empêche la cascade locale. La connexion est révoquée dans tous les cas pour bloquer la retrieval.

## AX Brain

Le paquet `packages/avatawork/ax-brain` est un plugin Composer `avatawork-plugin`. Son unique outil V1, `search_workspace_knowledge`, est en lecture seule, reçoit l'utilisateur/workspace Avatawork et délègue à `WorkspaceKnowledgeRetrievalService`. Il ne peut ni recevoir une clé Pinecone, ni importer, supprimer ou modifier un document.

## Validation locale

```powershell
php vendor/bin/phpunit tests/Unit/Rag
php vendor/bin/phpcs src/Rag packages/avatawork/ax-brain tests/Unit/Rag
php vendor/bin/phpstan analyse --memory-limit=3G --no-progress src/Rag src/Microsoft packages/avatawork/ax-brain/src
php scripts/verify-fresh-sqlite.php
php scripts/evaluate-rag-reference.php
npm run build
```

La validation MySQL réelle doit utiliser une instance dédiée. Ne jamais pointer les migrations de test vers une base partagée ou de production.

Au 02/10/2026 : PHPStan (niveau 5) ne relève aucune erreur sur ces trois chemins ; PHPMD relève 159 alertes de maintenabilité sur `src/Rag` et le plugin, dette acceptée. `Version45900` est irréversible et le retour arrière de `Version44900` échoue à mi-chemin : en production, restaurer la sauvegarde plutôt que redescendre les migrations. Détails dans [`status/ETAT-2026-10-02.md`](status/ETAT-2026-10-02.md).

## Ajouter un autre fournisseur

Implémenter `ManagedRagProviderInterface`, conserver `RagRetrievalScope`, les DTO normalisés et les validations post-retrieval, puis enregistrer l'adaptateur dans le bootstrap. La provenance, les ACL, l'audit, la génération et les références opaques restent inchangés. Un nouvel adaptateur doit réussir le même jeu TEVV et les mêmes tests de cloisonnement.
