# Adaptation doctrinale AX — Pinecone RAG et AX Brain

Niveau de décision : Investment-grade
Statut : contrainte d'architecture appliquée ; validation doctrine, DAF, DPO et RSSI en HOLD
Confiance : élevée sur l'alignement technique ; moyenne sur les exigences organisationnelles non signées
Validité de la doctrine lue au : 2026-08-23

Ce document est la seconde passe, séparée de `NEUTRAL-ARCHITECTURE.md`. Il n'altère pas l'architecture neutre figée et ne transforme pas une orientation doctrinale en preuve fournisseur. Les décisions explicites de la demande prévalent sur les éléments historiques de la doctrine.

## Matrice d'adaptation

| Architecture neutre | Doctrine AX | Adaptation retenue | Statut |
| --- | --- | --- | --- |
| Avatawork est le control plane | Acheter la plomberie, construire l'intelligence | Pinecone prépare et recherche ; Avatawork conserve identité, ACL, provenance, audit, génération et révocation | aligné |
| Interface Avatawork | La doctrine historique cite Claude, MCP et AX Gateway | La décision utilisateur remplace Claude et AX Gateway par Avatawork comme interface et orchestration ; aucun accès Claude/MCP n'est ajouté | décision explicite appliquée |
| AX Brain consomme un port de retrieval | AX Brain est la capacité documentaire de Vague 1 | AX Brain est livré comme plugin Avatawork en lecture seule ; le moteur partagé reste dans le bounded context `Rag` | aligné avec la hiérarchie Plugin-first demandée |
| Context API et génération Avatawork | Chaque claim matériel est sourcé ou déclenche abstention/escalade | Le plugin ne génère pas : il renvoie passages non fiables et citations locales au modèle Avatawork ; absence de preuve => abstention | aligné |
| Filtrage avant et revalidation après Pinecone | La sensibilité pilote le retrieval | Filtre workspace techniquement obligatoire, liste locale des imports autorisés, puis contrôle de chaque résultat ; Pinecone n'est jamais la source d'autorisation | aligné |
| Métadonnées Pinecone minimales | Propriétaire et sensibilité visibles | Seule une classification non sensible est envoyée ; propriétaire, URL et provenance détaillée restent dans Avatawork et alimentent la citation locale | adaptation privacy-by-design |
| Documents texte uniquement en V1 | Créa séparée des documents et devis | Le pipeline refuse les assets créatifs et limite/converit les formats documentaires explicitement autorisés | aligné |
| Pinecone Assistant Standard décidé | Le vector store et le LLM doivent être cadrés DAF et contractuellement | L'implémentation locale avance avec fake ; abonnement, clé, corpus client et pilote restent HOLD | aligné |
| Région `eu` demandée | DPA, localisation et non-entraînement requis pour Confidentiel/Critique | La contradiction documentaire `region=eu` / stockage de fichiers annoncé `us-central1` bloque tout pilote avec données sensibles avant preuve contractuelle | HOLD bloquant pilote |
| Un Assistant distinct par workspace | Aucune fuite inter-périmètre tolérée | Partition distante par Assistant, références opaques et filtres obligatoires ; isolation démontrée aussi localement | aligné |
| Aucun outil d'écriture AX Brain V1 | « L'IA assiste, le collaborateur signe » | Outil `search_workspace_knowledge` uniquement ; aucune diffusion, dépense ou action client autonome | aligné |

## Exigences doctrinales devenues critères d'acceptation

- Chaque import possède un propriétaire local, une classification et une provenance SharePoint retrouvable ; aucun de ces états ne vit dans un nom de fichier.
- Les contenus `Critique` sont refusés par défaut tant qu'une allowlist AX Trust et l'accord DPO/RSSI ne sont pas matérialisés.
- Les citations sont construites depuis la provenance Avatawork autorisée, jamais depuis une URL signée Pinecone.
- Les extraits restent marqués comme contenu externe non fiable jusque dans l'appel de génération.
- Les logs ne contiennent ni contenu, ni nom de fichier, ni question brute, ni clé, ni URL fournisseur.
- La fiche technique, le runbook, la réversibilité et les métriques TEVV doivent rester vivants avant toute production.

## Déviations et décisions restantes

- **Déviation approuvée par la demande** : Avatawork, et non Claude, est l'interface et l'orchestrateur. Cette intégration ne crée donc ni connecteur MCP ni AX Gateway.
- **Adaptation approuvée par la demande** : AX Brain est un plugin Avatawork. Il peut être présenté comme produit doctrinal, mais son packaging logiciel V1 est un plugin read-only au-dessus d'un service RAG partagé.
- **À confirmer** : la doctrine lue n'est pas une approbation DPO/RSSI/DAF et ne fixe pas à elle seule les seuils GO du pilote.
- **HOLD** : DPA Pinecone, non-réutilisation pour entraînement, rétention, suppression vérifiable, résidence effective des blobs et traitements de support.
- **HOLD** : budget DAF, corpus non sensible, golden set, propriétaires métier/technique, SLO/RTO/RPO et revue indépendante.

## Décision

**GO vers Gate 1 pour l'implémentation locale et les tests au fake. HOLD pilote et production.**
