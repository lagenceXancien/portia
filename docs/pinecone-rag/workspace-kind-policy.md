# Politique des workspaces personnels et partagés

## Contrat produit

- `personal` est créé automatiquement avec un compte Avatawork. Son nom peut changer sans modifier son type.
- `shared` est créé volontairement depuis l’interface ou l’API et peut accueillir une équipe.
- SharePoint et les connaissances du workspace sont toujours interdits dans `personal`.
- Le propriétaire est le seul à configurer Microsoft 365, les Sources SharePoint et le moteur de connaissances.
- Un membre d’un workspace partagé peut uniquement relier sa propre identité Microsoft et consulter les documents que SharePoint confirme comme lisibles.

## Ordre du garde central

`WorkspaceKnowledgePolicyService` et `WorkspaceKnowledgeAccessControl` appliquent, avant tout appel fournisseur : appartenance active, type partagé, activation globale, droit du forfait, activation du workspace et permission propriétaire pour les opérations d’administration. La recherche revalide ensuite l’identité Microsoft et les droits effectifs du document.

La règle `personal` est également vérifiée dans `WorkspaceKnowledgeRetrievalService`. Une route ou un outil qui contournerait par erreur l’interface ne peut donc pas transmettre un passage au modèle.

## Classification historique

La migration `Version45800` est additive :

- `Personal` exact sans membre ni invitation devient `personal` ;
- `Personal` avec membre ou invitation reste `shared` et passe à vérifier ;
- les autres noms deviennent `shared` ;
- un workspace personnel ayant déjà des données Microsoft, SharePoint ou RAG passe à vérifier sans suppression de données.

L’administrateur corrige le type depuis la fiche workspace. Un passage de `shared` vers `personal` est refusé tant qu’un membre ou une invitation existe et bloque immédiatement les connaissances. Chaque correction est inscrite dans le journal de sécurité.

## Configuration opérateur

- `site.workspace_cap = 1` limite un utilisateur à son espace personnel.
- Une limite individuelle de `2` ou plus autorise les futurs propriétaires à créer des workspaces partagés.
- `pinecone.is_enabled` coupe globalement les connaissances SharePoint.
- Le droit de forfait `search_workspace_knowledge` et la connexion RAG activent ensuite la capacité workspace par workspace.

Les invariants « pas de SharePoint dans Personal » et « contrôle effectif SharePoint obligatoire » ne sont pas configurables.

## Rollback

Couper l’interrupteur global ou le droit du forfait. Les workspaces, conversations, connexions, Sources et index sont conservés ; le Chat général reste utilisable. Aucune donnée n’est supprimée pendant un incident.
