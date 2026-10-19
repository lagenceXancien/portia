# US-173 — Note de traçabilité de l'empreinte de référence et diff d'arborescence

**Statut : à refaire sur la version fusionnée.** Les empreintes et le diff d'arborescence portent sur le commit `50c6c30` de la branche du lot 2, qui n'est pas la version finale : la version de référence pour le test d'intrusion est la version fusionnée (branche `fusion/v51`), à figer une fois sa CI verte. Voir [FUSION-V51.md](FUSION-V51.md).

À faire contresigner par le vendeur. Préparée le 2026-10-01 par le
développement, valeurs recalculées le 2026-10-08 sur le commit final du lot 2 (C2-51). **Non signée.** Tant qu'elle ne l'est pas, le point reste
une anomalie significative au sens de l'audit.

## 1. Ce que cette note établit

| Point | Valeur |
| --- | --- |
| Arbre importé du vendeur | commit `afe753fcd099ca7b356e9dd590482d65e992330f`, « Premier commit » du 01/09/2026, 3 230 fichiers |
| Dernier commit poussé à ce jour | `50c6c308b1ccf86a0f8ff1305023fea42839c911`, 08/10/2026, commit final du lot 2 |
| Commit de référence de la livraison | **à décider**, voir [US-174](US-174-reference-version-decision.md) ; les valeurs ci-dessous sont celles du dernier commit poussé et seront recalculées sur le commit retenu |
| Méthode d'empreinte | `scripts/release-archive.sh`, décrite dans [US-170](US-170-delivery-package.md) |

## 2. Empreintes du dernier commit poussé

Fichier complet : [US-172-SHA256SUMS-50c6c30.txt](US-172-SHA256SUMS-50c6c30.txt).

| Objet | SHA-256 |
| --- | --- |
| `avatawork-4.1.1-50c6c308b1cc.tar.gz` | `25ef2a225bb62452c5ea36cad3903d1a162e88cc73551a618033a16867e8f005` |
| `avatawork-4.1.1-50c6c308b1cc.zip` | `459da3a3f3af38390d70f8651de928057b769fcab0eabe32fbdf5d907dedffde` |
| périmètre src/ (2154 files) | `b0c166fda95f096bc6b9be7583e9c2e0658665de4bb37697bd9e4f9702fe7ee8` |
| périmètre config/ (7 files) | `91b29b5dc54b8cfa86c4a5d3b745a74467d42190e3d5819dc81ddf9ad1884055` |
| périmètre migrations/ (157 files) | `efb07c42dd86c9830fbc193110bc788280696763471e3cb0c4ffe0a30c940fb8` |
| périmètre tests/ (360 files) | `fbd5e3db6ce39142bc2beb2fb5f6966ad88a688ab6a5a7d169c1be1753c9bc7d` |
| périmètre core (src config migrations tests) | `61e822fff03d0f0250825fc84e9833d4b031973a8fa4c25ae67c2a33cb6a7111` |

## 3. Lien avec l'empreinte de l'audit

| Élément | Audit, 26/08/2026 | Aujourd'hui | Lecture |
| --- | --- | --- | --- |
| Commit | `3a25f206` sur `yvesZIO10/Avatawork`, SHA complet jamais confirmé | absent de ce dépôt | la chaîne entre l'arbre audité et l'arbre importé passe par le vendeur : c'est l'objet de sa signature |
| `migrations/` | `6e82f614…` | `efb07c42…` | les 153 fichiers de migration de l'audit sont inchangés ; 2 versions ajoutées par la remédiation, Version44500 et Version44600, chacune en MySQL et en SQLite (4 fichiers : `git diff --name-only 2e35248 664b20b -- migrations/`). Dans la version fusionnée, elles sont renommées Version20261015100000 et Version20261015100100 : les numéros 44500 et 44600 étaient déjà pris par d'autres migrations de la V5.1 |
| `VERSION`, `LICENSE`, `CHANGELOG.md` | identiques | identiques | |
| `src/`, `config/`, `tests/` | autres valeurs | autres valeurs | modifiés par la remédiation, commit par commit |
| Arborescence complète | non reproductible : archive de l'audit avec `.env` et fichiers `._*` | reproductible depuis git | |

## 4. Diff d'arborescence exhaustif

Fichier : [US-173-tree-diff-afe753f-50c6c30.txt](US-173-tree-diff-afe753f-50c6c30.txt),
une ligne par fichier, avec l'empreinte git du contenu avant et après.

| Statut | Fichiers |
| --- | --- |
| ajoutés | 244 |
| supprimés | 41 |
| modifiés | 135 |
| renommés | 1 |

Chaque ligne du diff correspond à un ou plusieurs commits du dépôt, dont
les messages citent les stories ou les corrections C2-xx du lot 2. Les
41 fichiers supprimés sont : les rapports et scripts de l'audit précédent,
retirés par l'import du 13/09/2026 (`ad56e83`) ; une note de déploiement ;
un gestionnaire de requête vide, `DocView.php`, retiré le 25/09/2026
(`fb12cae`) ; et les 33 fichiers du module Publication (gestionnaires de
requête `Blog/` et `Admin/Blog/`, vues `blog/` et `admin/blog/`), retirés
par C2-38 (retrait fait sur proposition ; décision du propriétaire non
tracée : décision attendue, approbateur à désigner). Le seul renommage est
la table des voix Azure, déplacée de `src/` vers `data/` (US-110).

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
