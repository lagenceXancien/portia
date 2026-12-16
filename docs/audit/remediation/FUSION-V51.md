# Version fusionnée (branche `fusion/v51`) : ce que devient le dossier de preuve

Note du 16/10/2026.

## Ce qui a changé

Ce dossier de preuve a été écrit sur la branche de remédiation de Levi :
lot 1 dans la pull request n° 9, lot 2 dans la n° 11, fusionnées dans `main`
le 15/10/2026 (`664b20b`) sans approbation de revue. Ses preuves portent sur
le commit `50c6c30` du 08/10/2026.

La version fusionnée, branche `fusion/v51`, réunit ces corrections et le
produit V5.1. Elle remplace la branche de Levi comme version de référence :
c'est elle que le test d'intrusion d'Infosoluces doit viser
([US-180](US-180-pentest-scope.md)), une fois figée avec une CI verte
([US-174](US-174-reference-version-decision.md)). Les preuves sur `50c6c30`
restent dans le dossier comme historique ; les journaux bruts (`.txt`) ne
sont pas modifiés.

## À refaire sur la version fusionnée

| Preuve | Document | Pourquoi |
| --- | --- | --- |
| Recette finale | [US-182-acceptance-report.md](US-182-acceptance-report.md) | rejouée sur `50c6c30` ; la CI a échoué au commit suivant (`618975e`, test instable des tâches planifiées, corrigé par `0e0c181`) |
| Scan Trivy, SBOM | [US-018-scan-report.md](US-018-scan-report.md) | dépendances et code différents ; le scan de l'image Docker est réintégré dans `vulnerability-scan` (C-058) |
| Empreintes SHA-256, diff d'arborescence | [US-170-delivery-package.md](US-170-delivery-package.md), [US-173-traceability-note.md](US-173-traceability-note.md), [US-174-reference-version-decision.md](US-174-reference-version-decision.md) | à régénérer sur le commit figé de `fusion/v51` |
| Tests sur MySQL | [US-056-mysql-production.md](US-056-mysql-production.md) et notes liées | exécutés sur MySQL 8.0.46 ; la CI fusionnée et `docker-compose.yml` utilisent MySQL 8.4.10 |
| Santé | [US-060-health-endpoints.md](US-060-health-endpoints.md) | `/health/version` reste public dans la version fusionnée (lu par le script de déploiement) ; la sonde du stockage objet est revenue sur `main` (C-103) |
| Sauvegarde et restauration par la CI | [US-084-restoration-test.md](US-084-restoration-test.md) | le job `docker-stack` (C2-09) est revenu dans la CI fusionnée le 16/10 ; il ne vérifie plus le mode production à la place du script, il exige que `first-start.sh` l'écrive ; preuve verte à joindre |
| Scan hebdomadaire (C2-12, US-016) | [CHECKLIST.md](CHECKLIST.md), point 1 | actif seulement quand le workflow est sur la branche par défaut (`main`) ; preuve d'une première exécution planifiée à joindre |
| Preuves de la CI de Levi | exécution [37763876809](https://github.com/lagenceX/portia/actions/runs/37763876809) | ses artefacts expirent le 22/10/2026 : à télécharger et archiver hors du dépôt avant cette date |

La CI fusionnée compte onze jobs de pull request (avec le retour de `object-storage-integration`, C-103), les mêmes que les onze
contrôles requis de `.github/rulesets/main-protection.json`. Ils ne sont pas
imposés tant que la protection de `main` n'existe pas
([US-151](US-151-branch-protection.md)).

## Reporté

| Sujet | Stories | État dans la version fusionnée |
| --- | --- | --- |
| Stockage objet S3 | US-070 à US-076 | **revenu sur `main` le 10/11/2026 (C-103)** : code de la version auditée, adapté à la V5.1 ; stockage local par défaut. Tests et limites : [US-071-object-storage.md](US-071-object-storage.md) |
| Miroir des fichiers du bucket de l'application | US-081, C2-07 | la commande `app:backup:vault` est reprise (copie hors site du jeu de sauvegarde) ; `mirror-files` et `restore-files` copient les fichiers du bucket dès que `STORAGE_DRIVER=s3` (C-103) ; rien à copier tant que les fichiers restent sur le disque local |

## Image Docker et Agents

Décision d'Yves du 16/10/2026 : avant l'ouverture du 28/10, l'image Docker
fait tourner le site, les tâches planifiées et les sauvegardes, comme livrée
par la remédiation. Les processus des Agents (Temporal, ouvriers RoadRunner,
collecteur d'événements, rendu des montages, ffmpeg) n'y sont pas : ils
tournent sur la recette, installée sans Docker (`scripts/provision-vps.sh`).
Ils seront ajoutés à l'image après le 28/10.

## Décisions en attente

Aucune des décisions suivantes n'a de trace d'approbation. Chacune est une
proposition, décision attendue, approbateur à désigner.

| Sujet | Document |
| --- | --- |
| Exceptions CVE de `.trivyignore.yaml` (US-017, C-029) : ramenées à 26 entrées HIGH/CRITICAL approuvées nominativement par Yves SIENI ; contre-signature de L'AGENCE X attendue | [US-012-go-binary.md](US-012-go-binary.md), [US-018-scan-report.md](US-018-scan-report.md) |
| Avis Debian sans correctif (C2-11) | [US-018-unfixed-cve-decision.md](US-018-unfixed-cve-decision.md) |
| Purge de l'historique Git déjà exécutée le 25/09/2026 : validation du force-push non tracée | [US-002-history-purge.md](US-002-history-purge.md) |
| « Décisions du 04/10/2026 » : hébergeur Scaleway, bucket sans versionnement, retrait du module Publication (C2-38) | [US-054-iac-decision.md](US-054-iac-decision.md), [US-073-storage-retention-decision.md](US-073-storage-retention-decision.md), [US-173-traceability-note.md](US-173-traceability-note.md) |
| RTO et RPO (24 h cités comme acquis dans la note IaC) | [US-086-rto-rpo-decision.md](US-086-rto-rpo-decision.md), [US-054-iac-decision.md](US-054-iac-decision.md) |
| Revue a posteriori des pull requests n° 9 et n° 11 | [US-150-code-owners-decision.md](US-150-code-owners-decision.md) |
