# Logiciels open source : choix de licence et conformité

Licences des dépendances qui demandent une décision ou une obligation
particulière (US-120, US-122). L'inventaire complet est dans
[OPEN_SOURCE_INVENTORY.md](OPEN_SOURCE_INVENTORY.md) ; les vérifications
sont dans le
[dossier de remédiation](../audit/remediation/US-120-open-source-licences.md).

Ce document décrit des faits techniques et un choix. Il ne vaut pas avis
juridique : la confirmation écrite du choix relève du vendeur ou du
responsable juridique (US-124).

Avatawork est un logiciel propriétaire (fichier `LICENSE` du dépôt). Il
est exploité comme un service ; son image Docker contient les bibliothèques
PHP de production, avec leurs fichiers de licence.

## 1. Paquets Nette : licence BSD-3-Clause retenue

Trois paquets sont publiés sous trois licences au choix de l'utilisateur :
BSD-3-Clause, GPL-2.0-only ou GPL-3.0-only.

| Paquet | Version verrouillée | Présent parce que |
| --- | --- | --- |
| `nette/php-generator` | v4.1.8 | dépendance directe : la commande `app:make:module` génère du code |
| `nette/schema` | v1.3.6 | dépendance de `league/config` |
| `nette/utils` | v4.1.5 | dépendance des deux paquets précédents |

La fiche d'audit citait `nette/schema` v1.3.2 et `nette/utils` v4.0.6. Les
versions verrouillées aujourd'hui sont celles du tableau ; les licences
sont les mêmes.

**Choix : Avatawork utilise ces trois paquets sous la licence
BSD-3-Clause**, que Nette nomme « New BSD License ». Le fichier
`license.md` de chaque paquet autorise ce choix sans notification :
« You may use Nette Framework under the terms of either the New BSD
License or the GNU General Public License (GPL) version 2 or 3. »

Ce que ce choix implique :

| Obligation de la BSD-3-Clause | Comment elle est remplie |
| --- | --- |
| Conserver la notice de copyright et le texte de licence dans les redistributions | le fichier `license.md` de chaque paquet est livré intact dans `vendor/nette/*/` de l'image ; le texte est reproduit ci-dessous |
| Ne pas utiliser le nom « Nette Framework » pour promouvoir le produit | à respecter dans les supports du produit ; le nom n'apparaît pas dans le dépôt en dehors des dépendances et de ce document |

Les licences GPL ne sont pas retenues : aucune de leurs obligations ne
s'applique à Avatawork au titre de ces paquets.

### Texte de la licence retenue

Texte repris du fichier `license.md` distribué avec les trois paquets,
identique dans les trois.

```text
New BSD License

Copyright (c) 2004, 2014 David Grudl (https://davidgrudl.com)
All rights reserved.

Redistribution and use in source and binary forms, with or without modification,
are permitted provided that the following conditions are met:

    * Redistributions of source code must retain the above copyright notice,
    this list of conditions and the following disclaimer.

    * Redistributions in binary form must reproduce the above copyright notice,
    this list of conditions and the following disclaimer in the documentation
    and/or other materials provided with the distribution.

    * Neither the name of "Nette Framework" nor the names of its contributors
    may be used to endorse or promote products derived from this software
    without specific prior written permission.

This software is provided by the copyright holders and contributors "as is" and
any express or implied warranties, including, but not limited to, the implied
warranties of merchantability and fitness for a particular purpose are
disclaimed. In no event shall the copyright owner or contributors be liable for
any direct, indirect, incidental, special, exemplary, or consequential damages
(including, but not limited to, procurement of substitute goods or services;
loss of use, data, or profits; or business interruption) however caused and on
any theory of liability, whether in contract, strict liability, or tort
(including negligence or otherwise) arising in any way out of the use of this
software, even if advised of the possibility of such damage.
```

## 2. Bibliothèques sous LGPL

| Paquet | Version | Licence déclarée | Rôle |
| --- | --- | --- | --- |
| `phpoffice/phpword` | 1.4.0 | LGPL-3.0-only | lecture des documents Word téléversés, rendu des modèles de sortie `.docx` |
| `smalot/pdfparser` | v2.12.0 | LGPL-3.0 | lecture du texte des fichiers PDF téléversés |

Un troisième paquet LGPL, `phpcompatibility/php-compatibility`, est un
outil de développement. Il n'est pas installé dans l'image de production.

### Constats

| Point | Constat |
| --- | --- |
| Présence | les deux paquets sont dans `composer.lock`, section de production, et dans `vendor/` de l'image |
| Mode d'utilisation | chargés par l'autoload de Composer et appelés par leurs classes publiques ; trois fichiers d'Avatawork les utilisent |
| Intégration statique | aucune : pas de copie de leur code dans `src/`, pas de fichier du dépôt dans leurs espaces de noms |
| Œuvre dérivée | aucune classe d'Avatawork n'étend une classe de ces bibliothèques |
| Modification | aucune : `vendor/` est identique à l'archive officielle, fichier par fichier ; aucun mécanisme de patch |
| Textes de licence | livrés dans l'image : `COPYING` et `COPYING.LESSER` pour phpword, `LICENSE.txt` pour pdfparser |
| Remplacement | la bibliothèque est un dossier distinct, remplaçable par une autre version compatible sans toucher au code d'Avatawork |

Fichiers d'Avatawork qui appellent ces bibliothèques :

| Fichier | Bibliothèque |
| --- | --- |
| `src/Ai/Infrastructure/Services/DocumentReader/Readers/WordDocumentReader.php` | phpword |
| `src/Shared/Infrastructure/Documents/Templates/DocxOutputTemplateRenderer.php` | phpword |
| `src/Ai/Infrastructure/Services/DocumentReader/Readers/PdfDocumentReader.php` | pdfparser |

### Ce que la LGPL demande dans cette situation

| Obligation | État |
| --- | --- |
| Signaler l'usage de la bibliothèque et fournir le texte de la licence | ce document et les fichiers de licence livrés |
| Permettre de remplacer la bibliothèque par une version modifiée | remplie par construction : bibliothèque séparée, liée à l'exécution par l'autoload |
| Publier les modifications apportées à la bibliothèque | sans objet : aucune modification |
| Publier le code d'Avatawork | non : la LGPL ne l'exige pas pour un programme qui utilise la bibliothèque sans la modifier |

Ces obligations s'appliquent en cas de distribution. Si le logiciel, ou
son image, est remis à un tiers, par exemple lors d'une cession, les
fichiers de licence doivent accompagner la livraison : c'est le cas de
l'image actuelle.

### Ce qui changerait l'analyse

| Événement | Conséquence |
| --- | --- |
| Modifier un fichier de l'une de ces bibliothèques | les modifications devraient être publiées sous LGPL |
| Copier leur code dans `src/` | intégration statique : analyse à refaire |
| Ajouter un mécanisme de patch Composer | la vérification d'absence de modification devient à refaire à chaque version |

La vérification du point « Modification » est à rejouer à chaque mise à
jour de ces paquets ; la procédure est dans le dossier de remédiation.

## 3. Autres licences à surveiller

| Licence | Paquets | Situation |
| --- | --- | --- |
| MPL-2.0 | `lightningcss` et ses binaires | outil de construction des feuilles de style, non modifié, absent de l'image |
| CC-BY-4.0 | `caniuse-lite` | données de compatibilité des navigateurs, outil de construction, absent de l'image |
| `proprietary` | quatre paquets `avatawork/*` | paquets internes du dépôt, dossier `packages/` |

Aucune dépendance sous GPL seule ni sous AGPL n'est présente.

## 4. Garde-fou

`node scripts/license-inventory.mjs --check` s'exécute dans la CI. Il
échoue si l'inventaire versionné n'est plus à jour, ou si une dépendance
arrive avec une licence qui n'est ni permissive ni déjà examinée. Une
nouvelle licence GPL, LGPL, AGPL, multi-licence ou absente ne peut donc
pas entrer sans décision écrite dans ce script.

## 5. Points ouverts

| Point | Responsable |
| --- | --- |
| Confirmation écrite du choix BSD-3-Clause | vendeur ou juridique, US-124 |
| Notices des bibliothèques JavaScript regroupées dans les fichiers servis au navigateur : 6 des 65 fichiers construits contiennent une notice de licence | à examiner par le juridique ; correctif possible à la construction |
| Licences des images, polices et autres ressources non logicielles | hors de cet inventaire |
