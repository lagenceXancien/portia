# US-018 — Rapport de scan final et SBOM

Date : 2026-09-25. Outil : Trivy 0.74.0 (base de vulnérabilités du jour), même
version que le job `vulnerability-scan` de la CI. Périmètre : dépendances
Composer et npm verrouillées, arbre `node_modules` installé (binaires inclus)
et image Docker de production construite depuis le `Dockerfile`.

## Résultats

| Cible | Critique | Haute | Commentaire |
| --- | ---: | ---: | --- |
| `composer.lock` (Composer) | 0 | 0 | après US-010, US-011, US-013 |
| `package-lock.json` (npm) | 0 | 0 | après US-013 |
| `node_modules` : paquets Node installés | 0 | 0 | 2 avis moyens sur vitest (outil de test, hors gate) |
| `node_modules` : binaire Go esbuild | 1 | 21 | binaire présent en deux exemplaires ; acceptés avec expiration au 2026-12-31, voir US-012 et `.trivyignore.yaml` |
| Image Docker, paquets Debian 12.15 | 17 | 298 | **0 avec correctif disponible** : exclus du gate (`ignore-unfixed`), visibles dans le rapport JSON |
| Image Docker, dépendances Composer installées | 0 | 0 | |

Verdict du gate CI (CRITIQUE/HAUTE corrigeables, hors exceptions justifiées) :
**0 alerte**. Les commandes de reproduction sont dans le job
`vulnerability-scan` de `.github/workflows/ci.yml` ; les rapports JSON de chaque
exécution sont archivés dans l'artefact `vulnerability-scan-<sha>`.

## SBOM CycloneDX

Régénéré avec `node scripts/generate-sbom.mjs` ; deux générations successives
produisent un fichier identique (reproductible, vérifié en CI par `cmp`).

| Fichier | SHA-256 |
| --- | --- |
| `composer.lock` | `35944eb8f43be6c8938187d9f7d23ef7ce7cb8eda47f182f8828d92ab7c70daa` |
| `package-lock.json` | `db5a165ddfe4c05e8704fac55502c83760e11141b94d2016fa7399cd6cff3673` |
| `avatawork.cdx.json` | `4c21027fdd635b36498608c00c1e1d5c35b473185e9a5aba21fc0d24211d640a` |

Le SBOM lui-même est produit à chaque exécution de la CI (artefact
`dependency-audit-<sha>`, fichier `avatawork.cdx.json`).
