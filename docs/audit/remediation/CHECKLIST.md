# Checklist finale : une ligne, un état, une preuve

Les 44 points de l'onglet « Checklist finale » du plan de remédiation
(US-181), avec l'état constaté le 08/10/2026 sur le commit final du lot 2 déployé
en recette (`50c6c30`) et le lien vers la preuve. Le procès-verbal de recette est dans
[US-182-acceptance-report.md](US-182-acceptance-report.md).

**Version fusionnée (branche `fusion/v51`).** Les états ci-dessous sont ceux
du 08/10/2026 sur `50c6c30`, qui n'est pas la version finale. Ce qui est à
refaire sur la version fusionnée, ce qui est reporté et les décisions en
attente sont dans [FUSION-V51.md](FUSION-V51.md).

Lecture des états :

| État | Sens |
| --- | --- |
| Fait | vérifié sur la recette Docker ou par la CI du commit |
| Fait, décision attendue | la partie technique est livrée ; une décision de l'acquéreur ou du DPO reste à prendre |
| Attend le vendeur | pièce ou signature que seul le vendeur peut fournir |
| Attend l'acquéreur | action qui appartient à l'acquéreur ou à son prestataire |
| Hors périmètre du développement | suivi par une autre personne |

## Sécurité

| N° | Point | État | Preuve |
| --- | --- | --- | --- |
| 1 | Scan Trivy sans CVE critique ou haute non corrigée | Fait : job CI bloquant ; exécution hebdomadaire avec issue au propriétaire en cas d'échec (C2-12), actif seulement quand le workflow est sur la branche par défaut (`main`), pour la version fusionnée après sa fusion dans `main` ; preuve d'une première exécution planifiée encore à joindre ; exceptions datées, approbateur à désigner ; rapport régénéré sur `50c6c30` le 08/10, à refaire sur la version fusionnée ; avis Debian sans correctif : décision attendue (C2-11) | [US-018-scan-report.md](US-018-scan-report.md), [US-018-unfixed-cve-decision.md](US-018-unfixed-cve-decision.md), job « Trivy CVE gate » de la CI |
| 2 | Scan Gitleaks propre | Fait : historique complet, 41 Mo, aucune fuite le 08/10 | [US-002-history-purge.md](US-002-history-purge.md), [US-182-acceptance-log.txt](US-182-acceptance-log.txt) §7 |
| 3 | Semgrep sans erreur critique non justifiée | Fait : règles de sécurité PHP bloquantes en CI | [US-027-sql-review.md](US-027-sql-review.md), [US-023-unlink-inventory.md](US-023-unlink-inventory.md) |
| 4 | Hash bcrypt codé en dur supprimé | Fait : revue des portes cachées, test `NoHardcodedPasswordHashTest` | [US-021-hidden-auth-review.md](US-021-hidden-auth-review.md) |
| 5 | Concaténations SQL corrigées | Fait : trois sites corrigés ou prouvés, revue globale | [US-027-sql-review.md](US-027-sql-review.md) |
| 6 | Suppressions de fichiers sécurisées | Fait : 24 `unlink` remplacés par une fonction unique, testée | [US-023-unlink-inventory.md](US-023-unlink-inventory.md) |
| 7 | HSTS activé | Fait : émis en HTTPS direct ou derrière un proxy de confiance ; inscription preload à décider | `SecurityHeadersMiddlewareTest`, [US-032-hsts-preload-decision.md](US-032-hsts-preload-decision.md) |
| 8 | Health check opérationnel | Fait : `/health/live`, `/health/ready`, `/health`, `/health/version` administrateur ; dans la version fusionnée, `/health/version` reste public (lu par le script de déploiement) et la sonde du stockage objet est retirée : à refaire | [US-060-health-endpoints.md](US-060-health-endpoints.md), [US-182-acceptance-log.txt](US-182-acceptance-log.txt) §2 |

## Dépendances et licences

| N° | Point | État | Preuve |
| --- | --- | --- | --- |
| 9 | `composer.lock` mis à jour | Fait : aucun avis de sécurité, audit bloquant en CI | [US-014-tests.md](US-014-tests.md), [US-182-acceptance-log.txt](US-182-acceptance-log.txt) §7 |
| 10 | `package-lock.json` mis à jour | Fait : aucun avis élevé (vitest 5.0.3 le 08/10) ; exceptions datées pour esbuild | [US-012-go-binary.md](US-012-go-binary.md) |
| 11 | SBOM CycloneDX régénéré | Fait : généré, valide, reproductible, à chaque exécution de la CI ; régénéré sur `50c6c30` le 08/10 ; à refaire sur la version fusionnée | [US-018-scan-report.md](US-018-scan-report.md), [US-182-acceptance-log.txt](US-182-acceptance-log.txt) §7 |
| 12 | Choix BSD-3-Clause pour Nette documenté | Fait ; confirmation écrite du vendeur attendue | [US-120-open-source-licences.md](US-120-open-source-licences.md), [US-124-licence-confirmation-request.md](US-124-licence-confirmation-request.md) |
| 13 | Note LGPL pour phpword et pdfparser | Fait : aucune modification, usage par autoload | [US-120-open-source-licences.md](US-120-open-source-licences.md), [US-121-vendor-comparison-log.txt](US-121-vendor-comparison-log.txt) |
| 14 | Inventaire des licences à jour | Fait : 433 paquets, contrôlé en CI | [../../legal/OPEN_SOURCE_INVENTORY.md](../../legal/OPEN_SOURCE_INVENTORY.md) |

## Architecture

| N° | Point | État | Preuve |
| --- | --- | --- | --- |
| 15 | Stockage objet migré vers S3, ou plan validé | Fait, décision attendue (branche du lot 2) : code, migration et tests livrés ; fournisseur et rétention à décider. **Reporté après l'ouverture du 28/10 dans la version fusionnée** (stockage local seulement) | [US-071-object-storage.md](US-071-object-storage.md), [US-070-object-storage-provider-decision.md](US-070-object-storage-provider-decision.md), [US-073-storage-retention-decision.md](US-073-storage-retention-decision.md) |
| 16 | MySQL configuré pour la production | Fait : refus de démarrage hors MySQL, CI sur MySQL 8.4.10 dans la version fusionnée (8.0.46 au commit `50c6c30`), recette sur MySQL (exécuté sur 8.0 ; à rejouer sur 8.4) | [US-056-mysql-production.md](US-056-mysql-production.md), [US-059-schema-review.md](US-059-schema-review.md) |
| 17 | Documentation IaC produite | Attend l'acquéreur : fiche de décision rédigée (C2-53), outil à choisir ; hébergeur Scaleway : proposition — décision attendue (approbateur à désigner) ; US-055 suit la décision | [US-054-iac-decision.md](US-054-iac-decision.md), [../../infrastructure/TARGET_ARCHITECTURE.md](../../infrastructure/TARGET_ARCHITECTURE.md) |
| 18 | Dockerfile et Compose disponibles | Fait : image épinglée, sans root, démarrage vérifié | [US-050-runtime-environment.md](US-050-runtime-environment.md), [US-005-docker-startup.txt](US-005-docker-startup.txt) |
| 19 | Documentation HA produite | Fait, décision attendue : palier de disponibilité à choisir | [US-090-multi-instance.md](US-090-multi-instance.md), [US-092-high-availability-decision.md](US-092-high-availability-decision.md) |

## Exploitation

| N° | Point | État | Preuve |
| --- | --- | --- | --- |
| 20 | Scripts de sauvegarde créés | Fait : exécuté sur la recette le 08/10 et à chaque PR par le job CI `docker-stack` (C2-09) ; ce job est revenu dans la CI fusionnée le 16/10, preuve verte et recette à refaire | [US-084-restoration-test.md](US-084-restoration-test.md), [US-182-acceptance-log.txt](US-182-acceptance-log.txt) §6 |
| 21 | Scripts de restauration créés | Fait | [US-084-restoration-test.md](US-084-restoration-test.md) |
| 22 | Test de restauration documenté | Fait : environnement vierge le 30/09, et à chaque PR sur une pile jetable, « identical to the backup » (C2-09) ; job absent de la CI fusionnée | [US-084-restoration-test-log.txt](US-084-restoration-test-log.txt), [US-084-restoration-test.md](US-084-restoration-test.md) |
| 23 | DRP, RTO, RPO documentés | Fait, décision attendue : RTO et RPO à fixer, DRP en version de travail | [US-086-rto-rpo-decision.md](US-086-rto-rpo-decision.md), [../../infrastructure/DISASTER_RECOVERY.md](../../infrastructure/DISASTER_RECOVERY.md) |
| 24 | Endpoint `/health` fonctionnel | Fait : HTTP 200 sur la recette | [US-182-acceptance-log.txt](US-182-acceptance-log.txt) §2 |
| 25 | Procédure de déploiement testée | Fait : rejouée depuis un répertoire neuf, puis à chaque recette ; rejeu par un tiers à faire | [US-053-deployment.md](US-053-deployment.md) |

## Qualité

| N° | Point | État | Preuve |
| --- | --- | --- | --- |
| 26 | Couverture de code instrumentée | Fait : PCOV, rapports Clover et HTML | [US-100-coverage.md](US-100-coverage.md) |
| 27 | Rapport de couverture produit | Fait : job CI, artefact à chaque exécution ; 42 % des lignes | [US-100-coverage.md](US-100-coverage.md) |
| 28 | Plan de montée en couverture défini | Fait, décision attendue : paliers proposés à valider | [../../developer/COVERAGE.md](../../developer/COVERAGE.md) |
| 29 | Tests ajoutés sur les zones critiques | Fait : paiement, authentification, autorisation, stockage, IA, effacement, export | [US-100-coverage.md](US-100-coverage.md), [US-105-risk-area-tests.md](US-105-risk-area-tests.md) |
| 30 | CODEOWNERS mis à jour | Fait, décision attendue : huit zones définies, un seul responsable, noms à fournir | [US-150-code-owners-decision.md](US-150-code-owners-decision.md) |

## Livraison et cession

| N° | Point | État | Preuve |
| --- | --- | --- | --- |
| 31 | Archive propre depuis le commit de référence | Fait, décision attendue : script et exclusions livrés ; commit de référence à décider | [US-170-delivery-package.md](US-170-delivery-package.md) |
| 32 | Empreintes SHA-256 recalculées | Fait : reproductibles, recalculées sur `50c6c30` le 08/10 ; à refaire sur la version fusionnée, référence du test d'intrusion | [US-172-SHA256SUMS-50c6c30.txt](US-172-SHA256SUMS-50c6c30.txt) |
| 33 | Diff d'arborescence contresigné | Attend le vendeur : diff refait sur `50c6c30` le 08/10, à refaire sur la version fusionnée ; signature manquante | [US-173-tree-diff-afe753f-50c6c30.txt](US-173-tree-diff-afe753f-50c6c30.txt) |
| 34 | Note de traçabilité signée | Attend le vendeur | [US-173-traceability-note.md](US-173-traceability-note.md) |
| 35 | Documentation fournisseur remise | Fait : 40 fournisseurs ; contrats, coûts et DPA à obtenir du vendeur | [US-130-external-suppliers.md](US-130-external-suppliers.md), [US-133-supplier-contracts-request.md](US-133-supplier-contracts-request.md) |
| 36 | Documentation infrastructure remise | Fait, sauf la production cible, US-054 et US-055 | [../../infrastructure/README.md](../../infrastructure/README.md) |
| 37 | Documentation d'exploitation remise | Fait | [../../RUNBOOK.md](../../RUNBOOK.md), [../../infrastructure/BACKUP.md](../../infrastructure/BACKUP.md) |

## Points vendeur et juridique

| N° | Point | État | Preuve |
| --- | --- | --- | --- |
| 38 | Extrait RCCM fourni | Attend le vendeur | [US-160-vendor-legal-request.md](US-160-vendor-legal-request.md) |
| 39 | Attestation d'identification signée | Attend le vendeur | [US-160-vendor-legal-request.md](US-160-vendor-legal-request.md) |
| 40 | Statut de la marque clarifié | Attend le vendeur ; usage des signes recensé | [US-165-trademark-symbols.md](US-165-trademark-symbols.md) |
| 41 | Domaine renouvelé | Hors périmètre du développement | suivi par le responsable, `US-001` |
| 42 | Code de transfert du domaine fourni | Attend le vendeur | [US-166-domain-transfer-request.md](US-166-domain-transfer-request.md) |
| 43 | Preuve du compte du bureau d'enregistrement | Attend le vendeur | [US-166-domain-transfer-request.md](US-166-domain-transfer-request.md) |
| 44 | Déclarations écrites du vendeur remises et rapprochées | Attend le vendeur : quatre demandes prêtes, aucune reçue | [US-124](US-124-licence-confirmation-request.md), [US-133](US-133-supplier-contracts-request.md), [US-160](US-160-vendor-legal-request.md), [US-173](US-173-traceability-note.md) |

## Décompte

Décompte du 08/10/2026 sur `50c6c30`. Dans la version fusionnée, le point 15
est reporté et les points 1, 8, 11, 20, 22, 32 et 33 sont à refaire.

| État | Points |
| --- | --- |
| Fait | 28 |
| Fait, décision attendue | 6 |
| Attend le vendeur | 8 |
| Attend l'acquéreur | 1 |
| Hors périmètre du développement | 1 |
| Non lancé : test d'intrusion, US-180 | hors checklist, [US-180-pentest-scope.md](US-180-pentest-scope.md) |

Aucun secret dans ce dossier : le scan Gitleaks de l'historique complet
est à zéro, et chaque journal archivé est relu avant dépôt.
