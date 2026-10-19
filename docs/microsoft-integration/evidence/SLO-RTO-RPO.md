# SLI, SLO, RTO/RPO et alertes — template

Ne renseigner aucune valeur sans mesure pilote, propriétaire et approbation.

| Indicateur | Définition/partition | Seuil | Fenêtre | Propriétaire | Alerte/runbook | Preuve test |
|---|---|---|---|---|---|---|
| OAuth success | tenant/workspace pseudonymisés | HOLD | HOLD | HOLD | HOLD | HOLD |
| Graph latency/error/throttle | mode/capability | HOLD | HOLD | HOLD | HOLD | HOLD |
| Import freshness/failure | workspace/tenant | HOLD | HOLD | HOLD | HOLD | HOLD |
| Upload success/unknown | workspace/tenant | HOLD | HOLD | HOLD | HOLD | HOLD |
| Queue age/fairness | workspace/tenant | HOLD | HOLD | HOLD | HOLD | HOLD |
| RTO metadata Avatawork | sauvegarde chiffrée | HOLD | exercice | HOLD | restauration | HOLD |
| RPO metadata Avatawork | sauvegarde chiffrée | HOLD | exercice | HOLD | restauration | HOLD |

Le contenu source détenu par SharePoint n’entre pas dans le RPO Avatawork. Les copies RAG internes, leurs sauvegardes et leur purge suivent la décision DPO distincte.
