# US-012 — Binaire Go concerné par GO-2026-4337

Date : 2026-09-25. Outil : Trivy 0.74.0 (`trivy rootfs` sur `node_modules/`).

## Identification

| Élément | Valeur |
| --- | --- |
| Binaire | `esbuild` (compilateur JavaScript, écrit en Go) |
| Paquets npm porteurs | `esbuild@0.25.12` (`node_modules/esbuild/bin/esbuild`) et `@esbuild/linux-x64@0.25.12` (`node_modules/@esbuild/linux-x64/bin/esbuild`) |
| Origine | dépendance de `vite@6.4.3` (contrainte `esbuild ^0.25.0`) |
| Toolchain Go embarquée | `go1.23.12` |
| Constat Trivy | 46 avis (1 critique, 21 hauts, 21 moyens, 2 faibles, 1 inconnu), dont GO-2026-4337 (`golang.org/x/sys`, CVE-2026-39824) |
| Présence dans l'image Docker de production | **Non** : l'image ne contient pas `node_modules`, les assets sont compilés dans une étape de build séparée |

## Tentative de mise à jour

| Version esbuild | Toolchain Go | Résultat du build Vite 6 |
| --- | --- | --- |
| 0.25.12 (actuelle, dernière 0.25.x) | 1.23.12 | OK |
| 0.26.0 | 1.23.12 | non testé : même toolchain vulnérable |
| 0.27.3 à 0.27.7 | 1.25.7 | **échec** : « Transforming destructuring to the configured target environment is not supported » |
| 0.28.2 | 1.26.5 | **échec** : même erreur |

Aucune version compilée avec Go ≥ 1.24.13 n'est compatible avec Vite 6.
Les binaires esbuild ≥ 0.27 ne portent plus les métadonnées de build Go : Trivy
ne les analyse plus (angle mort à garder en tête lors de la montée de version).

## Décision

- esbuild reste en 0.25.12 tant que le projet est sur Vite 6.
- Exposition réelle : outil de développement et de build uniquement, lancé en
  sous-processus local (stdio), sans écoute réseau, absent de l'image livrée.
  Les CVE concernent les serveurs TLS/HTTP de la bibliothèque standard Go, non
  sollicités par cet usage.
- Les 46 avis sont proposés en exception dans `.trivyignore.yaml` (US-017),
  avec justification et expiration en trois vagues (2026-11-16, 2026-12-14,
  2027-01-04). Le champ approbateur indique une approbation attendue dans la
  revue de la PR #11, fusionnée le 15/10/2026 sans approbation : proposition —
  décision attendue (approbateur à désigner). À l'échéance la CI échoue de
  nouveau : la montée de version de Vite doit être décidée avant.
