# ADR-001 — Pinecone Assistant derrière un port RAG Avatawork

- Statut : accepté pour implémentation locale ; HOLD pilote
- Date : 2026-08-23
- Propriétaire : À définir par l'autorité

## Contexte

[DÉCISION] Pinecone Assistant Standard est la cible du pilote. [CONTRAINTE] Avatawork reste le control plane : identité, ACL, workspaces, imports SharePoint, provenance, audit, révocation et génération finale.

Le pipeline Microsoft existant importe explicitement des documents depuis Graph après contrôle des bindings et conserve une copie privée ainsi que la provenance. Le retrieval local est déjà workspace-scoped. L'intégration ne doit ni dupliquer cette autorité ni créer un accès SharePoint direct depuis Pinecone.

## Décision

1. Ajouter un bounded context `Rag` avec des ports applicatifs indépendants du SDK fournisseur.
2. Implémenter Pinecone Assistant comme adaptateur de ces ports en utilisant l'API HTTP versionnée `2026-04`.
3. Utiliser la Context API `POST /assistant/chat/{assistant_name}/context` comme voie principale ; la génération reste dans Avatawork.
4. Créer un Assistant distinct par workspace avec un nom opaque déterministe et non révélateur.
5. Exiger un scope de retrieval contenant toujours la référence workspace et la liste non vide des imports autorisés. Le fournisseur n'est jamais l'unique source d'autorisation.
6. Conserver la provenance SharePoint complète et les versions ACL localement. Pinecone ne reçoit que des références opaques et une classification non sensible.
7. Ne jamais exposer au navigateur le secret, l'hôte data, les identifiants Pinecone ou les `signed_url`. Les champs `signed_url` sont supprimés dès normalisation.
8. Conserver le RAG local comme baseline/fallback et la source documentaire Avatawork comme base de réindexation pour la sortie fournisseur.

## Contrats fournisseur vérifiés

- Le control plane crée les assistants via `https://api.pinecone.io/assistant/assistants` et retourne un hôte data.
- `region` accepte `us` ou `eu` ; Avatawork demande `eu` et refuse un downgrade silencieux.
- Les upserts avec identifiant de fichier stable utilisent `PUT /assistant/files/{assistant}/{file_id}` et sont asynchrones.
- Upload, upsert et suppression retournent une opération en version `2026-04`; les statuts documentés sont `Processing`, `Completed`, `Failed`.
- La Context API accepte `filter`, `top_k` (maximum 64) et `snippet_size` (512 à 8192). Avatawork désactive le multimodal/binaire pour la V1.
- Les métadonnées fichier sont plates, limitées à 16 KB, sans clés commençant par `$`, et ne sont modifiables qu'en remplaçant le fichier.
- Les URLs signées peuvent apparaître dans les réponses fichier/contexte et sont publiquement accessibles jusqu'à expiration : elles sont traitées comme sensibles et supprimées.

Sources officielles, vérifiées le 2026-08-23 :

- https://docs.pinecone.io/reference/api/2026-04/assistant/create_assistant
- https://docs.pinecone.io/reference/api/2026-04/assistant/upsert_file
- https://docs.pinecone.io/reference/api/2026-04/assistant/describe_operation
- https://docs.pinecone.io/reference/api/2026-04/assistant/list_operations
- https://docs.pinecone.io/reference/api/2026-04/assistant/context_assistant
- https://docs.pinecone.io/guides/assistant/files-overview
- https://docs.pinecone.io/reference/api/assistant/assistant-limits

## Conséquences

- Le fournisseur reste remplaçable, mais les documents doivent être réindexés lors d'une sortie.
- Un Assistant par workspace augmente le nombre d'objets ; le plan Standard documente actuellement un nombre illimité d'Assistants par projet, à revérifier avant procurement.
- La V1 ne peut pas modifier les métadonnées en place : un changement d'ACL/version/classification déclenche un upsert/remplacement idempotent.
- La disponibilité du retrieval dépend du data host retourné ; seuls `api.pinecone.io` et un hôte HTTPS validé sous `pinecone.io`, fixé sur le binding local, sont autorisés.
- La documentation fichiers mentionne actuellement Google Cloud Storage `us-central1` même pour Assistant ; ce conflit avec l'objectif de résidence EU impose HOLD pilote jusqu'à clarification contractuelle.

## Sortie fournisseur

1. ouvrir le coupe-circuit et empêcher les nouveaux appels ;
2. exporter les associations, opérations, métriques et provenances locales ;
3. reconstruire l'index du fournisseur cible depuis les copies privées autorisées ou réimporter explicitement depuis SharePoint ;
4. exécuter le golden set et les tests d'isolation sur le nouvel adaptateur ;
5. basculer workspace par workspace ;
6. supprimer les fichiers puis les Assistants Pinecone, réconcilier les suppressions et conserver l'audit minimal selon la politique approuvée.

## Réexamen

Réexaminer si l'API `2026-04` est dépréciée, si la résidence/les sous-traitants changent, si les limites/prix changent, si Pinecone n'offre plus la Context API, ou si les tests TEVV échouent. Date de revue : À définir par l'autorité.
