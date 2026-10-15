# Architecture neutre du RAG managé Avatawork

Niveau de décision : Investment-grade
Statut : GO vers Gate 1 — implémentation locale réversible uniquement
Confiance : Élevée — dépôt inspecté et contrats fournisseur vérifiés sur les sources officielles datées
Couverture des preuves : Non mesurée
Inconnues bloquantes : résidence réelle des fichiers Assistant en région EU ; volumes et pics ; SLO/RTO/RPO ; politique de rétention ; corpus et seuils TEVV
Décisions humaines requises : validation DPO/RSSI de la résidence et du traitement ; propriétaires métier/technique ; seuils du benchmark ; approbation du pilote
Validité des sources au : 2026-08-23

Ce document fige la passe d'architecture neutre. Il ne contient aucune doctrine AX et ne vaut pas autorisation de pilote, d'achat ou de production.

## Problème et route

- [CONTRAINTE] Pinecone Assistant Standard est le fournisseur décidé pour le pilote. Ce choix est traité comme une contrainte, pas comme une preuve technique.
- [DONNÉE INTERNE] Avatawork dispose déjà d'un pipeline SharePoint explicite et workspace-scoped : Graph via Avatawork, vérification du binding, téléchargement backend, scan, extraction, provenance, indexation locale et retrieval ACL.
- [DONNÉE INTERNE] Les modules suivent une architecture DDD modulaire `Domain` / `Application` / `Infrastructure`, avec `Presentation` comme adaptateur HTTP.
- [FAIT EXTERNE] Pinecone Assistant expose une Context API dédiée à la récupération de passages sans imposer Pinecone Chat.

Route retenue : RAG managé + génération Avatawork. Les routes agentiques d'écriture et Pinecone Chat sont écartées de la V1 par contrainte de périmètre.

Baseline conservée : le retrieval local `WorkFolderContextRetrievalService` reste disponible comme mode dégradé et chemin de sortie. Il ne doit pas être supprimé pendant le pilote.

## Carte DDD existante

| Bounded context | Responsabilité actuelle | Impact Pinecone |
| --- | --- | --- |
| `Workspace` | tenant, membres, `authz_version`, secrets BYOK | identité et partition d'autorisation restent locales |
| `Access` | décisions de droits sur les ressources et WorkFolders | contrôle avant requête et revalidation après résultat |
| `Microsoft` | Entra, Graph, SharePoint, bindings, imports, provenance | reste l'unique voie SharePoint ; publie un import contrôlé vers `Rag` |
| `WorkFolder` | contexte, blocs, retrieval local | baseline et fallback local, source des droits sur binding |
| `Ai` | modèles, génération, collection d'outils | consomme les passages normalisés ; ne reçoit aucun secret Pinecone |
| `Assistant` | assistants Avatawork et outils autorisés | héberge l'expérience utilisateur, sans devenir un assistant Pinecone |
| `Plugin` | découverte et boot de packages Avatawork | enregistre la capacité AX Brain en lecture seule |
| nouveau `Rag` | ports, état distant, opérations, retrieval sécurisé | seul bounded context autorisé à connaître les adaptateurs RAG |

## Frontières de confiance

```text
Navigateur
  -> Presentation Avatawork (authn, CSRF, workspace)
  -> Application Microsoft (ACL + import explicite)
  -> Microsoft Graph (contenu SharePoint)
  -> stockage privé/quarantaine Avatawork
  -> Application Rag (provenance + idempotence)
  -> adaptateur Pinecone (secret serveur uniquement)

Modèle Avatawork
  -> plugin AX Brain
  -> service de retrieval Rag (authn + ACL + scope obligatoire)
  -> Context API Pinecone (filtres obligatoires)
  -> revalidation locale de chaque passage
  -> citations de provenance Avatawork
```

Les documents, métadonnées fournisseur, messages d'erreur, noms et URLs signées sont des entrées non fiables. Aucun contenu documentaire ne peut modifier le prompt système, les droits, le choix d'outil ou le workspace.

## Ports et dépendances

Les contrats sous `src/Rag/Application/Contracts` expriment :

- résolution/création d'un espace RAG distant ;
- upsert et suppression de fichier ;
- suivi d'opération ;
- récupération de contexte sous un `RagRetrievalScope` obligatoire ;
- usage normalisé.

Ils ne dépendentent d'aucun SDK Pinecone. L'adaptateur HTTP Pinecone est une implémentation remplaçable. Les contrôleurs HTTP et le plugin AX Brain n'utilisent que des services Application.

## Scénarios qualité à mesurer

| Stimulus | Réponse exigée | Mesure/gate |
| --- | --- | --- |
| requête sans documents autorisés | abstention locale, aucun appel fournisseur | test déterministe Gate 4 |
| résultat d'un autre workspace | rejet complet et événement sécurité pseudonymisé | test déterministe Gate 4/6 |
| timeout/429 fournisseur | Retry-After, backoff+jitter borné, puis erreur assainie | chaos fake Gate 2/6 |
| upload à résultat ambigu | `UNKNOWN_OUTCOME`, réconciliation par opération/fichier stable | test Gate 2/3 |
| retrait groupe/révocation | nouvelle version ACL requise, anciens passages rejetés | test Gate 4/6 |
| fournisseur indisponible | abstention ou fallback local explicitement signalé | Gate 4/6 |
| changement de fournisseur | réindexation depuis copies/provenances Avatawork | exercice de sortie Gate 6 |

Les seuils de latence, coût, précision, fraîcheur, RTO et RPO restent `HOLD` jusqu'à mesure et approbation. Aucune valeur générique n'est adoptée comme SLO.

## Inconnues et plan de preuve

| Inconnue | Impact | Propriétaire | Preuve attendue |
| --- | --- | --- | --- |
| stockage Assistant EU vs mention `us-central1` | résidence et conformité | Pinecone + DPO/RSSI | réponse contractuelle/DPA et test de région |
| volumes, pics et croissance | quotas, coût, latence | Produit | brief et corpus dimensionné |
| rétention copies/index | suppression et sauvegarde | DPO/Data owner | politique signée |
| seuils TEVV | décision pilote | Métier + validation indépendante | protocole pré-enregistré |
| SLO/RTO/RPO | opérabilité | Architecture/SRE | valeurs approuvées et exercices |

Décision Gate 0 : **GO vers Gate 1** pour le travail local et simulé. **HOLD pilote** tant que les preuves externes et décisions humaines ci-dessus manquent. Date de revue : À définir par l'autorité.
