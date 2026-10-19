# Dossier de preuve — remédiation audit Avatawork 4.1.1

Ce dossier rassemble les preuves d'exécution demandées par le plan de
remédiation (une entrée par story, référencée par son identifiant `US-xxx`).
Il ne contient jamais de secret, de donnée client ni de dump de production :
les journaux archivés ici sont relus avant dépôt et expurgés si nécessaire.

**Version fusionnée** : ce dossier a été écrit sur la branche du lot 2 ; la version fusionnée (branche `fusion/v51`) le remplace, voir [FUSION-V51.md](FUSION-V51.md).

**Entrée par point de la checklist finale** : [CHECKLIST.md](CHECKLIST.md). **Procès-verbal de recette** : [US-182-acceptance-report.md](US-182-acceptance-report.md).

| Story | Preuve | Contenu |
| --- | --- | --- |
| US-002 | [US-002-history-purge.md](US-002-history-purge.md) | Purge de l'historique Git : périmètre, empreintes des copies hors dépôt, résultat Gitleaks à zéro fuite, correspondance des commits. |
| US-012 | [US-012-go-binary.md](US-012-go-binary.md) | Identification du binaire Go visé par GO-2026-4337 (esbuild), tentatives de mise à jour, décision et exception datée. |
| US-014 | [US-014-tests.md](US-014-tests.md) | Rejeu complet des tests après mise à jour des dépendances : rapports JUnit PHPUnit (PHP 8.2) et Vitest. |
| US-018 | [US-018-scan-report.md](US-018-scan-report.md) | Rapport de scan Trivy final (dépendances, binaires, image Docker) et empreintes SHA-256 des locks et du SBOM. |
| US-021 | [US-021-hidden-auth-review.md](US-021-hidden-auth-review.md) | Revue des portes d'authentification cachées : hashes en dur, secrets littéraux, conditions d'environnement, chemins d'authentification, attribution du rôle admin. |
| US-023 à US-026 | [US-023-unlink-inventory.md](US-023-unlink-inventory.md) | Inventaire des 24 `unlink`, réconciliation des comptages, fonction de suppression unique, journalisation, tests et rapport Semgrep avant/après. |
| US-027 à US-030 | [US-027-sql-review.md](US-027-sql-review.md) | Construction des requêtes SQL : les trois sites de l'audit corrigés ou prouvés, revue globale des concaténations, rapport Semgrep avant/après et gate CI. |
| US-032 | [US-032-hsts-preload-decision.md](US-032-hsts-preload-decision.md) | Note de décision préparée pour l'acquéreur : inscription HSTS preload, préconditions, recommandation « plus tard ». |
| US-033 | [US-033-certificate-pinning-decision.md](US-033-certificate-pinning-decision.md) | Note de décision préparée pour l'acquéreur : certificate pinning, analyse de risque, recommandation option 1. |
| US-050 à US-052 | [US-050-runtime-environment.md](US-050-runtime-environment.md) | Environnement d'exécution documenté, conteneur sans processus root ni compilateur (comparaison avant/après, scan Trivy), gabarit `.env.example` complet et test de contrat. |
| US-053 | [US-053-deployment.md](US-053-deployment.md), [US-053-deployment-log.txt](US-053-deployment-log.txt) | Procédure de déploiement rejouée depuis un répertoire neuf, avec et sans Docker : installation, mise à jour, retour arrière, refus de démarrage. Fiche de rejeu par un tiers à remplir. |
| US-056 à US-058 | [US-056-mysql-production.md](US-056-mysql-production.md) | Refus de démarrage en production hors MySQL et exception tracée, connexion documentée à partir de valeurs mesurées, job CI MySQL et suite d'intégration, contrôles négatifs. |
| US-059 | [US-059-schema-review.md](US-059-schema-review.md) | Note de vérification du schéma MySQL (index, contraintes, collations, écart avec le mapping Doctrine, transactions, performances), essai de migration SQLite vers MySQL, recommandations. |
| US-070 | [US-070-object-storage-provider-decision.md](US-070-object-storage-provider-decision.md) | Note de décision préparée pour l'acquéreur : comparatif de quatre fournisseurs (coût, localisation, juridiction, fonctions S3, réversibilité), recommandation. |
| US-071, US-072, US-074 à US-076 | [US-071-object-storage.md](US-071-object-storage.md), [US-071-object-storage-log.txt](US-071-object-storage-log.txt) | **Reporté après l'ouverture du 28/10 dans la version fusionnée.** Stockage objet S3 : bucket privé et chiffré, contrôle d'accès avant téléchargement, URL signées, migration avec preuve et retour arrière, tests, journal de la recette. |
| US-072 | [US-072-upload-execution-finding.md](US-072-upload-execution-finding.md) | Constat critique corrigé : exécution de PHP et contenu actif dans `public/uploads` sous Nginx ; preuve avant et après ; autres constats d'autorisation relevés. |
| US-073 | [US-073-storage-retention-decision.md](US-073-storage-retention-decision.md) | Note de décision préparée pour le DPO : ce qui existe, ce qui doit être décidé (durées, versionnement, suppression), sans proposer de durée. |
| US-080 à US-085 | [US-084-restoration-test.md](US-084-restoration-test.md), [US-084-restoration-test-log.txt](US-084-restoration-test-log.txt), [US-082-schedule-log.txt](US-082-schedule-log.txt), [US-081-object-storage-backup-log.txt](US-081-object-storage-backup-log.txt) | Sauvegarde chiffrée de la base et des fichiers, copie hors site, planification et alertes, restauration complète sur environnement vierge avec contrôle d'intégrité et durées mesurées, cas d'échec. |
| US-086 | [US-086-rto-rpo-decision.md](US-086-rto-rpo-decision.md) | Note de décision préparée pour l'acquéreur : durées mesurées, ce que chaque niveau de RPO et de RTO entraîne, sans proposer de valeur. |
| US-087 à US-092 | [US-090-multi-instance.md](US-090-multi-instance.md), [US-090-cron-single-run-log.txt](US-090-cron-single-run-log.txt), [US-088-recovery-test-schedule-decision.md](US-088-recovery-test-schedule-decision.md), [US-092-high-availability-decision.md](US-092-high-availability-decision.md) | Architecture cible, tâches planifiées exécutées une seule fois avec plusieurs instances (mesure avant et après), prérequis et écarts restants, documentation de haute disponibilité, plan de reprise en version de travail, notes de décision pour l'acquéreur. |
| US-100 à US-104 | [US-100-coverage.md](US-100-coverage.md) | Couverture mesurée par PCOV sur tout `src/`, job CI et seuil de non-régression, rapport initial, plan d'augmentation proposé, tests des zones paiement et authentification avec la couverture avant et après. |
| US-105 à US-110 | [US-105-risk-area-tests.md](US-105-risk-area-tests.md) | Tests des zones autorisation, stockage de fichiers, fournisseurs d'IA, suppression et export de données, avec la couverture avant et après ; `samples.php` vérifié comme utilisé, puis déplacé hors de `src/`. |
| US-120 à US-124 | [US-120-open-source-licences.md](US-120-open-source-licences.md), [US-121-vendor-comparison-log.txt](US-121-vendor-comparison-log.txt), [US-124-licence-confirmation-request.md](US-124-licence-confirmation-request.md) | Choix BSD-3-Clause pour Nette, comparaison de `vendor/` avec les archives officielles, conformité LGPL, inventaire des licences contrôlé en CI, demande de confirmation écrite à signer. |
| US-130 à US-133 | [US-130-external-suppliers.md](US-130-external-suppliers.md), [US-133-supplier-contracts-request.md](US-133-supplier-contracts-request.md) | Tableau des 40 fournisseurs externes vérifié contre le code, configuration de chacun, plan de continuité par service, constats, demande des contrats, SLA, coûts et DPA au vendeur. |
| US-140 à US-144, US-150 | [US-140-governance.md](US-140-governance.md), [US-140-transition-period-decision.md](US-140-transition-period-decision.md), [US-143-knowledge-transfer-plan.md](US-143-knowledge-transfer-plan.md), [US-150-code-owners-decision.md](US-150-code-owners-decision.md) | Runbook opérationnel, documentation des onze modules et constats associés, zones de responsabilité, règle de revue, notes de décision pour la transition, le transfert de compétences et les responsables. |
| US-151, US-152 | [US-151-branch-protection.md](US-151-branch-protection.md) | Protection de `main` : refusée par l'offre GitHub actuelle, règles prêtes à appliquer, procédure et script de contrôle ; politique de revue, rôles et nombre d'approbations dans `CONTRIBUTING.md`. |
| US-160 à US-165 | [US-160-vendor-legal-request.md](US-160-vendor-legal-request.md), [US-165-trademark-symbols.md](US-165-trademark-symbols.md) | Pièces juridiques à fournir par le vendeur : RCCM, identification, titularité, statut de la marque ; recensement des signes de marque dans le produit, aucun signe de marque enregistrée trouvé, garde-fou par test. |
| US-166 à US-168 | [US-166-domain-transfer-request.md](US-166-domain-transfer-request.md) | Transfert du nom de domaine : constats DNS publics, procédure détaillée dans `docs/infrastructure/DOMAIN_TRANSFER.md`, pièces à fournir par le vendeur, suivi. |
| US-170 à US-172 | [US-170-delivery-package.md](US-170-delivery-package.md) | Exclusions du package de livraison dans `.gitattributes`, script d'archives et d'empreintes SHA-256 reproductibles, commit de référence à décider, recoupement avec les empreintes de l'audit. |
| US-173, US-174 | [US-173-traceability-note.md](US-173-traceability-note.md), [US-173-tree-diff-afe753f-50c6c30.txt](US-173-tree-diff-afe753f-50c6c30.txt), [US-172-SHA256SUMS-50c6c30.txt](US-172-SHA256SUMS-50c6c30.txt), [US-174-reference-version-decision.md](US-174-reference-version-decision.md) | Note de traçabilité à contresigner par le vendeur, diff d'arborescence exhaustif entre l'arbre importé et le dernier commit, empreintes complètes, clause contractuelle à décider. |
| US-180 | [US-180-pentest-scope.md](US-180-pentest-scope.md) | Cadrage du test d'intrusion pour le prestataire de l'acquéreur : périmètre, corrections à contre-tester, constats connus à inclure, conditions, livrables. Aucun test réalisé. |
| US-181, US-182 | [CHECKLIST.md](CHECKLIST.md), [US-182-acceptance-report.md](US-182-acceptance-report.md), [US-182-acceptance-log.txt](US-182-acceptance-log.txt) | Dossier de preuve indexé par point de checklist, recette finale exécutée sur la pile Docker au commit courant, procès-verbal à signer par l'acquéreur. |
| US-060, US-061 | [US-060-health-endpoints.md](US-060-health-endpoints.md) | Endpoints de santé complétés, version réservée aux administrateurs, HEALTHCHECK Docker, purge du cache au démarrage, preuves en recette. |
| US-005 | [US-005-docker-startup.txt](US-005-docker-startup.txt) | Log complet du premier démarrage `docker compose up -d --build` sur volumes vides : migrations MySQL, création de l'administrateur, services démarrés. |

## Comment reproduire une preuve

La procédure de recette est décrite dans le [README](../../../README.md#recette-docker-environnement-de-reference)
du dépôt. Après un démarrage sur volumes vides (`docker compose down -v` puis
`docker compose up -d --build`), le log s'obtient avec :

```bash
docker compose logs --no-color app > docs/audit/remediation/US-<numéro>-docker-startup.txt
```

Vérifier avant de commiter que le fichier ne contient aucune valeur de `.env`.
