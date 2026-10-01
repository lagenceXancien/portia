# US-173 — Note de traçabilité de l'empreinte de référence et diff d'arborescence

À faire contresigner par le vendeur. Préparée le 2026-10-01 par le
développement. **Non signée.** Tant qu'elle ne l'est pas, le point reste
une anomalie significative au sens de l'audit.

## 1. Ce que cette note établit

| Point | Valeur |
| --- | --- |
| Arbre importé du vendeur | commit `afe753fcd099ca7b356e9dd590482d65e992330f`, « Premier commit » du 01/09/2026, 3 230 fichiers |
| Dernier commit poussé à ce jour | `2e6f0e4b4e4abc3a9a85682d6cceb3ff0a8739ff`, 01/10/2026 |
| Commit de référence de la livraison | **à décider**, voir [US-174](US-174-reference-version-decision.md) ; les valeurs ci-dessous sont celles du dernier commit poussé et seront recalculées sur le commit retenu |
| Méthode d'empreinte | `scripts/release-archive.sh`, décrite dans [US-170](US-170-delivery-package.md) |

## 2. Empreintes du dernier commit poussé

Fichier complet : [US-172-SHA256SUMS-2e6f0e4.txt](US-172-SHA256SUMS-2e6f0e4.txt).

| Objet | SHA-256 |
| --- | --- |
| `avatawork-4.1.1-2e6f0e4b4e4a.tar.gz` | `df3849b7a34bdb971820e4dc4fd5fe2edf19e2d4074235a9abb1aedb2cf35306` |
| `avatawork-4.1.1-2e6f0e4b4e4a.zip` | `53018e6a996121f521a15506fa6b27ca251b6658f81e9947b922f5ea40d47976` |
| périmètre src/ (2161 files) | `bff0dbaa3f06ab82c321168c7f25286bac4e9671865efd0f59780352e3d8ec2d` |
| périmètre config/ (7 files) | `91b29b5dc54b8cfa86c4a5d3b745a74467d42190e3d5819dc81ddf9ad1884055` |
| périmètre migrations/ (153 files) | `6e82f61462e8158aca239df1e8b82282911c3dbe8ee62499b3697355cfc09c3a` |
| périmètre tests/ (332 files) | `a3f7c9eabdf8db2bc17d0a5e5dd47224c875e0e95a7c43666a5b1362ce2d0959` |
| périmètre core (src config migrations tests) | `3404437698097d1f8c62aed27718d50abe693c947c488dbf22fa7bf6fb5a9b21` |

## 3. Lien avec l'empreinte de l'audit

| Élément | Audit, 26/08/2026 | Aujourd'hui | Lecture |
| --- | --- | --- | --- |
| Commit | `3a25f206` sur `yvesZIO10/Avatawork`, SHA complet jamais confirmé | absent de ce dépôt | la chaîne entre l'arbre audité et l'arbre importé passe par le vendeur : c'est l'objet de sa signature |
| `migrations/` | `6e82f614…` | `6e82f614…` | identique : aucune migration n'a changé depuis l'audit |
| `VERSION`, `LICENSE`, `CHANGELOG.md` | identiques | identiques | |
| `src/`, `config/`, `tests/` | autres valeurs | autres valeurs | modifiés par la remédiation, commit par commit |
| Arborescence complète | non reproductible : archive de l'audit avec `.env` et fichiers `._*` | reproductible depuis git | |

## 4. Diff d'arborescence exhaustif

Fichier : [US-173-tree-diff-afe753f-2e6f0e4.txt](US-173-tree-diff-afe753f-2e6f0e4.txt),
une ligne par fichier, avec l'empreinte git du contenu avant et après.

| Statut | Fichiers |
| --- | --- |
| ajoutés | 181 |
| supprimés | 8 |
| modifiés | 91 |
| renommés | 1 |

Chaque ligne du diff correspond à un ou plusieurs commits du dépôt, dont
les messages citent les stories. Les huit fichiers supprimés sont : les
rapports et scripts de l'audit précédent, retirés par l'import du
13/09/2026 (`ad56e83`) ; une note de déploiement ; et un gestionnaire de
requête vide, `DocView.php`, retiré le 25/09/2026 (`fb12cae`). Le seul
renommage est la table des voix Azure, déplacée de `src/` vers `data/`
(US-110).

## 5. Ce que le vendeur atteste en signant

| N° | Attestation |
| --- | --- |
| 1 | L'arbre du commit `afe753fcd099ca7b356e9dd590482d65e992330f` est bien celui qu'il a livré, et correspond au code audité, aux écarts près qu'il déclare ci-dessous |
| 2 | Il n'a livré aucune autre version depuis |
| 3 | Les écarts entre l'arbre audité et l'arbre importé, s'il en existe, sont listés ici : |

Écarts déclarés par le vendeur :

| Fichier | Nature de l'écart | Raison |
| --- | --- | --- |
| | | |

## 6. Signatures

| | Nom et qualité | Date | Signature |
| --- | --- | --- | --- |
| Vendeur : | | | |
| Acquéreur : | | | |
