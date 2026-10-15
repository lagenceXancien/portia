# Sortie fournisseur et réindexation

## Préconditions

Nommer un responsable, figer les nouveaux imports, ouvrir un ticket d'audit et conserver les copies privées/provenances Avatawork autorisées. La base Pinecone n'est jamais la source unique de reconstruction.

## Exercice

1. fermer les coupes et exporter les états locaux non secrets : workspace, provenance, versions, ACL, opérations et métriques ;
2. implémenter le nouvel adaptateur derrière `ManagedRagProviderInterface` sans modifier les contrôleurs, AX Brain ou Microsoft Graph ;
3. créer un index/Assistant distinct par workspace chez la cible ;
4. réimporter depuis les copies privées autorisées ou, si nécessaire, relancer des imports SharePoint explicites ;
5. reconstituer les métadonnées opaques depuis la provenance locale et une nouvelle clé de références si la politique le demande ;
6. exécuter isolation workspace/tenant, révocation, injections, citations et jeu TEVV ;
7. basculer un workspace non sensible, puis progressivement ;
8. supprimer chaque Assistant Pinecone via `RagDataLifecycleService`, réconcilier et documenter les preuves fournisseur ;
9. invalider la clé Pinecone et retirer la configuration seulement après confirmation de suppression.

## Critères GO

Zéro fuite, citations exactes au seuil approuvé, abstention conforme, fraîcheur/latence/coût dans les seuils humains approuvés, suppression Pinecone confirmée et rollback testé. La baseline synthétique/fake ne suffit pas.
