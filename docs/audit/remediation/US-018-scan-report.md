# US-018 — Rapport de scan final, SBOM et empreintes

**Statut : à refaire sur la version fusionnée.** Le scan, le SBOM et les empreintes ci-dessous portent sur le commit `50c6c30` de la branche du lot 2, qui n'est pas la version finale : la version de référence pour le test d'intrusion est la version fusionnée (branche `fusion/v51`), à figer une fois sa CI verte. Voir [FUSION-V51.md](FUSION-V51.md). La CI fusionnée ne scanne pas l'image Docker (le scan revient avec l'étape Docker).

Date : 2026-10-08, régénéré sur le commit final du lot 2 (C2-50) :
`50c6c308b1ccf86a0f8ff1305023fea42839c911`. Outil : Trivy 0.74.0 (base de
vulnérabilités du 2026-10-08), même version que le job `vulnerability-scan`
de la CI. Périmètre : dépendances Composer et npm verrouillées, arbre
`node_modules` installé (binaires inclus) et image Docker de production
construite depuis le `Dockerfile` de ce commit (`BUILD_SHA` inscrit dans
l'image). Le rapport précédent (2026-09-25, commit `72d0c55`) est remplacé :
`composer.lock` et `package-lock.json` ont changé depuis.

## Résultats

| Cible | Critique | Haute | Commentaire |
| --- | ---: | ---: | --- |
| `composer.lock` (Composer) | 0 | 0 | `composer audit --locked` : aucun avis |
| `package-lock.json` (npm) | 0 | 0 | après la mise à jour de vitest 5.0.3 et source-map-js 1.2.2 du 2026-10-08 (CVE-2026-104848, CVE-2026-104849, CVE-2026-93749) ; 1 avis faible et 1 moyen sans correctif, hors gate |
| `node_modules` : paquets Node installés | 0 | 0 | 2 avis moyens ou faibles hors gate |
| `node_modules` : binaire Go esbuild | 2 | 42 | bibliothèque standard Go du binaire, présent en deux exemplaires ; exceptions datées en trois vagues (2026-11-16, 2026-12-14, 2027-01-04) proposées dans `.trivyignore.yaml`, approbateur à désigner, voir US-012 et C2-10 |
| Image Docker, paquets Debian 12.15 | 4 | 105 | **0 avec correctif disponible** : exclus du gate (`ignore-unfixed`), visibles dans le rapport JSON ; le 2026-09-25 l'image en comptait 17 et 298, réduits par `apt-get upgrade` dans le `Dockerfile` et l'image de base `php:8.2.34-fpm-bookworm` (C2-13) ; proposition, décision attendue, dans [US-018-unfixed-cve-decision.md](US-018-unfixed-cve-decision.md) (C2-11) |
| Image Docker, dépendances Composer installées | 0 | 0 | |
| Image Docker, `package-lock.json` embarqué | 0 | 0 | |

Les quatre critiques Debian sans correctif : CVE-2023-45853 (`zlib1g`, MiniZip, `will_not_fix`), CVE-2023-6879 (`libaom3`, décodeur AV1 de GD), CVE-2025-7458 (`libsqlite3-0`, SQLite refusé en production), CVE-2026-6653 (`libxml2`, déni de service sur XML forgé, `fix_deferred`).

Verdict du gate CI (CRITIQUE/HAUTE corrigeables, hors exceptions justifiées) :
**0 alerte**, confirmé par l'exécution
[37763876809](https://github.com/lagenceX/portia/actions/runs/37763876809)
de ce commit et par le rejeu local des trois scans avec les mêmes options.
Les commandes de reproduction sont dans le job `vulnerability-scan` de
`.github/workflows/ci.yml` ; les rapports JSON de chaque exécution sont
archivés dans l'artefact `vulnerability-scan-<sha>`.

## SBOM CycloneDX

Régénéré avec `node scripts/generate-sbom.mjs` sur ce commit ; deux
générations successives produisent un fichier identique (reproductible,
vérifié en CI par `cmp`). CycloneDX 1.7, valide.

| Fichier | SHA-256 |
| --- | --- |
| `composer.lock` | `1ece617ee68972c35826d15ffdd3df9f0db008b3aae33a9035428556df7c4fcb` |
| `package-lock.json` | `5980297caad8835b1e7db5b40177a124a455d96bdbe1a31182bc8a101ff8144c` |
| `avatawork.cdx.json` | `bb66390662f275929b25b8041d6333f29d05e8f693ed9fb87a2cbb2cac3403ea` |

Le SBOM lui-même est produit à chaque exécution de la CI (artefact
`dependency-audit-<sha>`, fichier `avatawork.cdx.json`).

## Empreintes de livraison

Produites par `scripts/release-archive.sh 50c6c308b1cc` ;
fichier complet : [US-172-SHA256SUMS-50c6c30.txt](US-172-SHA256SUMS-50c6c30.txt).

| Objet | SHA-256 |
| --- | --- |
| `avatawork-4.1.1-50c6c308b1cc.tar.gz` | `25ef2a225bb62452c5ea36cad3903d1a162e88cc73551a618033a16867e8f005` |
| `avatawork-4.1.1-50c6c308b1cc.zip` | `459da3a3f3af38390d70f8651de928057b769fcab0eabe32fbdf5d907dedffde` |
| périmètre src/ (2154 fichiers) | `b0c166fda95f096bc6b9be7583e9c2e0658665de4bb37697bd9e4f9702fe7ee8` |
| périmètre config/ (7 fichiers) | `91b29b5dc54b8cfa86c4a5d3b745a74467d42190e3d5819dc81ddf9ad1884055` |
| périmètre migrations/ (157 fichiers) | `efb07c42dd86c9830fbc193110bc788280696763471e3cb0c4ffe0a30c940fb8` |
| périmètre tests/ (360 fichiers) | `fbd5e3db6ce39142bc2beb2fb5f6966ad88a688ab6a5a7d169c1be1753c9bc7d` |
| périmètre core (src config migrations tests) | `61e822fff03d0f0250825fc84e9833d4b031973a8fa4c25ae67c2a33cb6a7111` |
