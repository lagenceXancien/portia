# Inconnues, exigences et décisions restantes

Ce tableau marque les informations absentes au lieu de les inventer. Le plan peut être implémenté par lots ; les inconnues bloquantes conditionnent la release, pas la remise de ce dossier.

| ID | Inconnue matérielle | Responsable proposé | Preuve attendue et point de résolution |
|---|---|---|---|
| U01 | Portée du support production App Server stdio avec clé API ; contradiction de présentation documentaire | Architecture / relation fournisseur | Réponse primaire ou documentation précise pour version et mode ; D00 avant ouverture |
| U02 | Hébergement réel capable d'exécuter workers isolés, runtime et stockage de sessions | Plateforme | Inventaire cible sans secrets, essai sandbox/ressources, modèle de déploiement ; D00/D02 |
| U03 | Borne de dépense fournisseur, exhaustivité et attribution des compteurs | Backend / Finance | Mesures API réelles, scénarios crash/compaction/outils, calcul d'exposition ; D04 |
| U04 | Modèles, tiers, outils et quotas accessibles à la clé Avatawork | Administrateur OpenAI / Backend | Liste réelle et tests sous clé de qualification ; D00/D02 |
| U05 | Volumes/pics, disponibilité, RTO/RPO, latence, délai d'annulation, rétention | Produit / Plateforme | Cibles signées avant tests charge/restauration ; D00/D09 |
| U06 | Conditions SaaS, données autorisées, régions, contrats et conservation des endpoints/outils réels | Responsable des données / achats | Analyse des flux et documents contractuels applicables ; avant release |
| U07 | Tarifs clients, crédits, remboursement, coûts absorbés, marge et budgets | Produit / Finance | Grille versionnée et cas chiffrés ; D04 |
| U08 | Connecteurs livrés, scopes réels, disponibilité Microsoft en production, idempotence des écritures | Produit / Intégrations | Fiche et recette par connecteur ; D06 |
| U09 | Reprise/crash/approbation avec la version runtime cible | Runtime / QA | Matrice V02/V04/V06 exécutée, aucune extrapolation de la reprise conversationnelle |
| U10 | Qualité et critères d'acceptation des compétences métier | Produit / QA | Corpus, rubric, seuils et évaluateurs ; D07/D09 |
| U11 | Équipe, capacité de delivery, budget, échéance, responsables support et validation | Propriétaire produit | Affectation nominative et plan de charge ; avant engagement de calendrier |

## Brief restant

- Objectif : expérience agentique complète dans Avatawork ; KPI quantifiés non fournis.
- Baseline : briques du dépôt connues, coûts/latences/volumes réels non mesurés.
- Données : dossiers/documents/contexte ; classification et droits des corpus réels à formaliser.
- Erreurs : coût d'une publication incorrecte, d'une fuite et d'un doublon non chiffré.
- Juridictions et obligations : non précisées ; ne pas inférer depuis la langue ou la devise.
- SI : dépôt PHP inspecté ; topologie production non vérifiée.
- CAPEX/OPEX/horizon/taux : non fournis ; modèle à compléter, pas de total.
- Propriétaires, adoption/formation, autorité de risque et revue indépendante : à désigner.
- Option retenue : App Server/API Avatawork ; pas de partage d'abonnement et pas de pilote demandé.

## Hypothèses d'architecture à qualifier

H01 : un runner TypeScript séparé peut être exploité sur l'infrastructure retenue.  
H02 : la frontière OS permet de cacher les credentials du moteur aux commandes exécutées.  
H03 : des bundles de sessions peuvent être restaurés sur le runtime épinglé sans credential.  
H04 : l'usage peut être rapproché assez précisément pour soutenir la grille commerciale.  
H05 : les capacités MCP nécessaires sont qualifiables avec l'identité et le transport retenus.

Chaque hypothèse a un test D02/D04/D05/Vxx ; aucun diagramme ne la transforme en fait. Date de revue des décisions : À définir par l'autorité, et obligatoirement lors d'un changement matériel.
