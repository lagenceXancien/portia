# US-170 à US-172 — Package de livraison, archives et empreintes

Date : 2026-10-01.

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-170 | Nettoyer le package de livraison | fait : exclusions déclarées dans `.gitattributes`, test de contrat |
| US-171 | Archives propres depuis le commit de référence | script livré ; **le commit de référence est à décider**, celui de l'audit n'existe pas dans ce dépôt |
| US-172 | Empreintes SHA-256 reproductibles | script livré, rejoué deux fois à l'identique ; valeurs du commit courant ci-dessous |

## US-170 — Exclusions

Déclarées dans `.gitattributes` par `export-ignore`, donc appliquées par
`git archive` sans autre outil :

| Exclu | Pourquoi |
| --- | --- |
| `.env`, `.env.*` | secrets ; `.env.example` reste, c'est le modèle |
| `public/uploads/**` | fichiers des utilisateurs ; `.htaccess` et `.gitkeep` restent, le premier interdit l'exécution sous Apache |
| `var/**` | état d'exécution ; `.htaccess` et `.gitkeep` restent |
| `node_modules/`, `vendor/` | dépendances installées, reconstruites depuis les verrous |
| `._*`, `.DS_Store`, `Thumbs.db`, `*.swp`, `.idea/`, `.vscode/` | fichiers locaux d'un poste |
| `empreinte_output/` | artefact de l'audit précédent, pas une source |

Aucun de ces chemins n'est suivi par git, à part le dossier de l'audit et
les fichiers `.htaccess` et `.gitkeep` conservés.
`DeliveryPackageContractTest`, 4 tests, vérifie les règles et l'absence de
ces fichiers dans l'index git.

Les règles s'appliquent au commit archivé, pas à la copie de travail. Elles
sont commitées depuis `2e6f0e4` (01/10/2026) : depuis ce commit, le script
construit l'archive de tout commit du dépôt. Essai du 01/10/2026 sur le
commit qui les introduit : l'archive compte 4 101 entrées, sans `.env`,
sans `empreinte_output/`, avec `.env.example` et les deux `.htaccess`. Sur
un commit antérieur aux règles, le script refuse l'archive à cause de
`empreinte_output/` : c'est le comportement attendu.

## US-171 — Commit de référence

| Point | Constat |
| --- | --- |
| Commit de l'audit | `3a25f206d3a74a01553fb4e3be72e622f01069b6` : **absent de `lagenceX/portia`**, dont l'historique commence par un import |
| Dépôt d'origine | `yvesZIO10/Avatawork`, non remis |
| Archives de l'audit | produites depuis un ZIP GitHub sans `.git`, avec `.env` et des fichiers `._*` : non reproductibles |

Décision à prendre, par l'acquéreur avec le vendeur :

| Option | Conséquence |
| --- | --- |
| A. Obtenir le dépôt d'origine | permet de rejouer l'empreinte de l'audit sur son commit ; n'apporte rien à la livraison, dont le code a changé depuis |
| B. Nouveau commit de référence : le commit de `main` qui reçoit la remédiation, étiqueté | archives et empreintes produites par le script sur ce commit ; c'est ce qui sera livré |

Le script accepte tout commit : la décision ne bloque pas l'outil.

```bash
scripts/release-archive.sh <commit> dist/
```

Il écrit `avatawork-<version>-<commit>.tar.gz`, `.zip`, la liste des
fichiers et `SHA256SUMS`, et refuse une archive qui contiendrait un
fichier exclu.

## US-172 — Empreintes

Méthode, lisible dans `scripts/release-archive.sh` :

| Empreinte | Calcul |
| --- | --- |
| Archives | SHA-256 du fichier produit par `git archive`, déterministe pour un commit donné : deux exécutions donnent le même octet près, vérifié |
| Périmètre : `src/`, `config/`, `migrations/`, `tests/`, et l'ensemble | pour chaque fichier suivi du chemin, SHA-256 de son contenu dans git ; liste « empreinte  chemin » triée ; SHA-256 de la liste |
| Fichiers clés | SHA-256 du contenu dans git |

Tout vient des objets git du commit, jamais du disque : un tiers qui a le
dépôt obtient les mêmes valeurs.

Empreintes du périmètre calculées le 01/10/2026 sur le commit
`71660543a1b0604503a2bf6b70bd92e8b936c71d`, à titre d'exemple de la méthode.
Elles ne dépendent pas des règles d'exclusion. Les valeurs qui font foi sont
celles du commit final du lot 2, régénérées avec le rapport de scan et le
SBOM (C2-50) et consignées dans [US-018-scan-report.md](US-018-scan-report.md)
avec le SHA de ce commit ; celles des archives sont produites au même moment :

| Périmètre | SHA-256 |
| --- | --- |
# Core perimeter: every tracked file under the path, content hashed, sorted, hashed
| src/ (2161 files) | `bff0dbaa3f06ab82c321168c7f25286bac4e9671865efd0f59780352e3d8ec2d` |
| config/ (7 files) | `91b29b5dc54b8cfa86c4a5d3b745a74467d42190e3d5819dc81ddf9ad1884055` |
| migrations/ (153 files) | `6e82f61462e8158aca239df1e8b82282911c3dbe8ee62499b3697355cfc09c3a` |
| tests/ (331 files) | `f646384add7129acdb7324cf6f62d80d43e6cc7afdc6aabdde1bbfe4d910c7d5` |
| core (src config migrations tests) | `26762281a6e9c86e1b63047a03e854a49c2abf8d17b5f97e8e16d2afb3b57452` |

Recoupement avec l'audit : l'empreinte de `migrations/`,
`6e82f61462e8158aca239df1e8b82282911c3dbe8ee62499b3697355cfc09c3a`, et
celles de `VERSION`, `LICENSE` et `CHANGELOG.md` sont **identiques** à
celles du rapport d'audit. La méthode est donc compatible avec la sienne,
et ces fichiers n'ont pas changé depuis l'audit. `src/`, `config/` et
`tests/` diffèrent : c'est l'effet de la remédiation, dont chaque commit
est tracé.

Le fichier `SHA256SUMS` complet du commit de référence sera versé ici une
fois ce commit décidé.
