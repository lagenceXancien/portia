# US-120 à US-124 — Licences open source

Date : 2026-09-30. Documents :
[docs/legal/OPEN_SOURCE.md](../../legal/OPEN_SOURCE.md),
[docs/legal/OPEN_SOURCE_INVENTORY.md](../../legal/OPEN_SOURCE_INVENTORY.md).
Journal de la comparaison :
[US-121-vendor-comparison-log.txt](US-121-vendor-comparison-log.txt).

Ces documents constatent des faits techniques. Ils ne valent pas avis
juridique.

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-120 | Choix BSD-3-Clause pour les paquets Nette | fait |
| US-121 | Absence de modification locale | fait : aucune modification |
| US-122 | Note de conformité LGPL | faite |
| US-123 | Inventaire des licences | fait, contrôlé en CI |
| US-124 | Confirmation écrite du choix | [demande prête](US-124-licence-confirmation-request.md), **signature du vendeur ou du juridique attendue** |

## US-120 — Choix de licence

| Critère | Preuve |
| --- | --- |
| Document dans `docs/legal/` | `OPEN_SOURCE.md`, paragraphe 1 |
| Choix BSD-3-Clause explicite pour les trois paquets | tableau des trois paquets et phrase de choix |
| Texte de licence inclus | repris du fichier `license.md` des paquets, identique dans les trois |

Écart avec la fiche : elle cite `nette/schema` v1.3.2 et `nette/utils`
v4.0.6. Les versions verrouillées sont v1.3.6 et v4.1.5, à la suite des
mises à jour de sécurité d'EP-01. `nette/php-generator` est bien en v4.1.8.
Les licences sont inchangées.

## US-121 — Absence de modification

Méthode : pour chacun des cinq paquets, téléchargement de l'archive
officielle à l'adresse et au commit inscrits dans `composer.lock`, puis
comparaison récursive avec `vendor/`.

| Paquet | Version | Fichiers | Différences |
| --- | --- | --- | --- |
| `nette/php-generator` | v4.1.8 | 44 | 0 |
| `nette/schema` | v1.3.6 | 15 | 0 |
| `nette/utils` | v4.1.5 | 39 | 0 |
| `phpoffice/phpword` | 1.4.0 | 337 | 0 |
| `smalot/pdfparser` | v2.12.0 | 62 | 0 |

| Mécanisme de modification | Constat |
| --- | --- |
| Commit installé et commit verrouillé | identiques pour les cinq paquets |
| `extra.patches` dans `composer.json` | absent |
| Greffon de patchs Composer | absent de `composer.lock` |
| Fichiers `.patch` ou `.diff` dans le dépôt | aucun |
| Dossier `vendor/` versionné | non : il est reconstruit depuis `composer.lock` |
| Script Composer écrivant dans `vendor/` | un seul, celui du SDK AWS, qui retire les services inutilisés de son propre paquet ; il ne touche aucun des cinq paquets |

Conclusion : aucune modification locale. Aucune obligation de publication
ne naît au titre de la LGPL.

Pour rejouer la vérification après une mise à jour d'un de ces paquets :

```bash
name=phpoffice/phpword   # ou un autre paquet
url=$(jq -r --arg n "$name" '.packages[] | select(.name == $n) | .dist.url' composer.lock)
curl -fsSL -o /tmp/package.zip "$url" && unzip -q /tmp/package.zip -d /tmp/package
diff -r --brief /tmp/package/*/ "vendor/$name" && echo "aucune différence"
```

## US-122 — Conformité LGPL

| Critère | Preuve |
| --- | --- |
| Présence documentée | `OPEN_SOURCE.md`, paragraphe 2 : paquets, versions, rôles |
| Usage par l'autoload de Composer | trois fichiers de `src/` appellent les classes publiques des bibliothèques |
| Pas d'intégration statique | aucun fichier du dépôt dans les espaces de noms `PhpOffice`, `Smalot` ou `Nette` |
| Pas d'œuvre dérivée non maîtrisée | aucune classe d'Avatawork n'étend une classe de ces bibliothèques |
| Textes de licence livrés | présents dans l'image Docker de recette : `COPYING.LESSER`, `LICENSE.txt`, `license.md` |

Un paquet LGPL supplémentaire, absent de la fiche :
`phpcompatibility/php-compatibility` 9.3.5, LGPL-3.0-or-later. C'est un
outil d'analyse en dépendance de développement ; il n'est pas installé dans
l'image de production, vérifié dans le conteneur de recette.

## US-123 — Inventaire

| Critère | Preuve |
| --- | --- |
| Inventaire généré | `node scripts/license-inventory.mjs --write` produit `OPEN_SOURCE_INVENTORY.md` depuis `composer.lock` et `package-lock.json` |
| `composer licenses` | recoupé : 171 paquets, mêmes décomptes par licence que l'inventaire |
| SBOM CycloneDX | produit et validé à chaque exécution de la CI, licences comprises ; artefact du job d'audit des dépendances |
| Licences NPM | 278 paquets, lues dans `package-lock.json` |
| Licences à surveiller signalées | section dédiée de l'inventaire : 23 entrées |

| Écosystème | Production | Développement |
| --- | --- | --- |
| Composer | 136 | 35 |
| npm | 83 | 195 |

| Famille | Paquets | Où |
| --- | --- | --- |
| GPL seule, AGPL | 0 | |
| Multi-licence avec GPL | 3 | Nette, production ; BSD-3-Clause retenue |
| LGPL | 3 | 2 en production, 1 en développement |
| MPL-2.0 | 12 | développement : `lightningcss` et ses binaires |
| CC-BY-4.0 | 1 | développement : `caniuse-lite` |
| Propriétaire | 4 | paquets internes `avatawork/*` |
| Licence non déclarée dans le verrou | 1 | `@ryangjchandler/alpine-tooltip` : MIT, lue dans le paquet |

Garde-fou : le job CI d'audit des dépendances exécute
`license-inventory.mjs --check`. Il échoue si l'inventaire est périmé ou si
une dépendance arrive avec une licence ni permissive ni examinée. Sept
tests Vitest couvrent le classement.

Conséquence pratique : une mise à jour de dépendance, y compris proposée
par Dependabot, demande de régénérer l'inventaire dans le même changement.

## Constats hors fiche

| Constat | Détail |
| --- | --- |
| Notices des bibliothèques JavaScript | 6 des 65 fichiers JavaScript construits contiennent une notice de licence. Les licences MIT, ISC et BSD demandent de conserver la notice dans les copies. À examiner par le juridique ; un correctif à la construction est possible |
| Ressources non logicielles | images, polices et sons ne sont pas couverts par cet inventaire |

## Contrôles

| Contrôle | Résultat |
| --- | --- |
| `license-inventory.mjs --check` | inventaire à jour, 449 paquets, aucun non examiné |
| Suite Vitest | réussie |
| Vérificateur de la chaîne d'approvisionnement | réussi |

Aucun fichier de `src/` n'est modifié.
