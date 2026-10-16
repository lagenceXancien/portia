# US-073 — Décision : cycle de vie, rétention, suppression et versionnement des fichiers

**Statut dans la version fusionnée (branche `fusion/v51`) : le bucket est reporté après l'ouverture du 28/10** (stockage local seulement). Voir [FUSION-V51.md](FUSION-V51.md).

Décision attendue de l'acquéreur, par son délégué à la protection des
données, avec le développement. Préparé le 2026-09-29.

Cette note ne propose aucune durée. La durée de conservation est une règle
métier et juridique : elle appartient au délégué à la protection des
données. La note décrit ce qui existe, ce qui doit être décidé et ce que
chaque choix entraîne.

## Ce que l'application fait déjà

| Mécanisme | Comportement vérifié |
| --- | --- |
| Suppression d'un élément | son fichier est supprimé du stockage qui le contient |
| Effacement d'un compte (`app:privacy:erasure`) | fichiers et embeddings du compte supprimés, y compris ceux écrits avant un changement de stockage |
| Gardes de l'effacement | exécution irréversible refusée sans `PRIVACY_ERASURE_ENABLED`, sans `PRIVACY_RETENTION_POLICY_VERSION` et sans attestation externe |
| Entrées temporaires de fournisseur | balayées par `app:security:sweep-luma-inputs` |
| Suspension légale | `app:privacy:legal-hold` bloque l'effacement d'un compte |

`PRIVACY_RETENTION_POLICY_VERSION` est l'identifiant de la politique
approuvée. Les règles du bucket décidées ici doivent porter le même
identifiant, pour que l'application et le stockage appliquent la même
politique.

## Ce qui doit être décidé

### 1. Durées de conservation par catégorie

| Catégorie | Emplacement dans le bucket | Durée | Événement de départ |
| --- | --- | --- | --- |
| Contenus générés : images, vidéos, sons, documents | `uploads/` | à décider | à décider |
| Documents téléversés par les utilisateurs | `private/uploads/` | à décider | à décider |
| Embeddings | `private/embeddings/` | à décider | à décider |
| Entrées temporaires de fournisseur | `uploads/provider-input/` | à décider | à décider |
| Ressources du site : logos, couvertures | `uploads/` | à décider | à décider |
| Journaux de migration | `var/log/` | à décider | à décider |

Point d'attention : une règle de cycle de vie supprime les objets par
préfixe et par âge. Elle ne sait pas qu'un compte est actif. Supprimer par
âge les contenus générés ou les documents d'un compte actif casserait
l'application. Pour ces catégories, la suppression doit rester à
l'initiative de l'application, à la suppression de l'élément ou du compte.

### 2. Versionnement

| | Option A : désactivé | Option B : activé |
| --- | --- | --- |
| Protection contre une suppression ou un écrasement par erreur | aucune côté stockage ; repose sur les sauvegardes | oui, l'ancienne version reste récupérable |
| Effacement demandé par une personne | immédiat | **incomplet tant que les anciennes versions existent** |
| Coût | le volume utile | le volume utile plus les versions |
| Règle nécessaire | aucune | purge des versions non courantes après un délai, à décider |

Avec l'option B, le délai de purge des anciennes versions devient la durée
réelle pendant laquelle une donnée effacée subsiste. Il doit figurer dans le
registre des traitements.

### 3. Suppression sécurisée

| Question | État |
| --- | --- |
| La suppression d'un objet est-elle définitive ? | oui sans versionnement ; non avec, jusqu'à la purge |
| Les sauvegardes du fournisseur contiennent-elles encore la donnée ? | à demander au fournisseur retenu (US-070) |
| Faut-il une attestation d'effacement du fournisseur ? | l'application exige déjà une attestation externe avant tout effacement irréversible |
| Verrouillage d'objets (conservation forcée) | incompatible avec l'effacement à la demande sur les mêmes objets ; à réserver à des données sans donnée personnelle |

### 4. Journal de migration

Le journal de `app:storage:migrate` contient des clés d'objets, qui
comportent des identifiants d'espace et d'utilisateur. Il est écrit avec
des droits restreints. Sa durée de conservation et son lieu d'archivage sont
à décider.

## Ce que le développement fera une fois la décision prise

| Décision | Travail |
| --- | --- |
| Durées et catégories | écrire les règles de cycle de vie du bucket, versionnées dans le dépôt, avec l'identifiant de politique |
| Versionnement activé | ajouter la règle de purge des versions et l'étendre à l'effacement d'un compte |
| Durée des entrées temporaires | aligner le balayage applicatif et la règle du bucket |
| Dans tous les cas | contrôle par `php bin/console app:storage:check`, qui affiche l'état du versionnement et le nombre de règles |

## Recommandation technique

Elle ne porte pas sur les durées.

- **Versionnement** : l'option A est la plus simple à concilier avec le
  droit à l'effacement. L'option B n'est acceptable qu'avec un délai de
  purge court et documenté. Proposition (citée ailleurs comme « décision du
  04/10/2026 », sans trace d'approbation) : option A, bucket sans
  versionnement ; les fichiers sont protégés par leur copie dans le bucket
  hors site des sauvegardes, avec des identifiants séparés (C2-07,
  BACKUP.md, paragraphe 8). Décision attendue (approbateur à désigner).
  `backup.sh` n'exige déjà plus le versionnement (C2-07).
- **Cycle de vie** : le limiter aux entrées temporaires de fournisseur et
  aux versions non courantes. Laisser à l'application la suppression des
  contenus rattachés à un compte.
- **Verrouillage d'objets** : ne pas l'utiliser sur les fichiers des
  utilisateurs.

## Décision

- Identifiant de la politique (`PRIVACY_RETENTION_POLICY_VERSION`) :
- Durées par catégorie : voir tableau complété en annexe
- Versionnement : ☐ désactivé (proposé ; appliqué par C2-07 avant décision) ☐ activé, purge des versions après :
- Cycle de vie des entrées temporaires :
- Conservation du journal de migration :
- Nom et fonction (délégué à la protection des données) :
- Date :
