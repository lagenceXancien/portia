# Déconnexion et suppression des données Pinecone

## Désactivation simple

Désactiver le workspace bloque les nouveaux appels de retrieval. Cela ne supprime pas les fichiers ni l'Assistant. Utiliser ce mode pour un arrêt temporaire.

## Révocation d'urgence

`RagDataLifecycleService::revokeWorkspace` met la connexion à `REVOKED`, ouvre le circuit et persiste immédiatement. Les résultats antérieurs ne sont plus acceptés car les ACL et l'état du workspace sont revalidés.

## Suppression d'un document

La demande passe par l'API Avatawork, vérifie le droit workspace et le WorkFolder, crée une opération idempotente puis réconcilie la suppression. Conserver la provenance locale selon la politique d'audit jusqu'à confirmation. Un résultat ambigu est répété/réconcilié ; une réponse 404 à une suppression est considérée idempotente.

## Suppression d'un workspace

Avant la cascade locale, `WorkspaceDeletingEvent` appelle `deleteWorkspaceData`. L'Assistant opaque est supprimé via le control plane Pinecone `2026-04`, ce qui couvre ses fichiers ; la connexion locale est révoquée même si le résultat est ambigu. Une erreur empêche la suppression locale afin de préserver la provenance nécessaire à une reprise. Après acceptation, la cascade MySQL/SQLite supprime connexions, binding Assistant, documents, opérations et métriques.

La réponse 200 de Pinecone signifie que la suppression est acceptée, pas qu'une preuve contractuelle d'effacement de sauvegarde est acquise. Avant clôture client, vérifier l'état fournisseur et les engagements de rétention.

## Retrait complet d'une entreprise

Exécuter `deleteEnterpriseData(tenant_id)` avant le workflow Microsoft de retrait : tous les workspaces locaux contenant une provenance de ce tenant sont traités, sans envoyer le tenant ID au fournisseur. Ensuite seulement révoquer Graph/Entra et appliquer la suppression/anonymisation locale. Le workflow entreprise complet reste HOLD tant que son autorité et sa procédure DPO ne sont pas approuvées.
