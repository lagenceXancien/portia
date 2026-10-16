# US-144 et US-150 — Décision : responsables par zone et revue de code obligatoire

Décision attendue de l'acquéreur, avec le développement. Préparé le
2026-09-30.

Cette note ne désigne personne. La fiche US-150 signale elle-même que les
noms et les équipes sont à fournir.

## État constaté sur GitHub le 30/09/2026

| Point | Constat |
| --- | --- |
| Propriétaire du dépôt | `lagenceX`, un **compte personnel**, pas une organisation |
| Équipes GitHub | impossibles : elles n'existent que dans une organisation. Les équipes `@lagenceX/backend-team` et `@lagenceX/security-team` citées par la fiche ne peuvent pas être créées en l'état |
| Protection de branche et règles de fusion | **indisponibles** : GitHub les refuse pour un dépôt privé avec l'offre actuelle du compte |
| Conséquence | rien n'empêche techniquement une fusion sans revue ; `CODEOWNERS` n'est qu'indicatif |
| Comptes ayant un accès en écriture | `yvesZIO10`, `LEVI-DEVIA`, `Ben-infosoluce`, `FannyTaffaneau` ; `lagenceX` en administrateur |
| Responsable dans `CODEOWNERS` | `@yvesZIO10` seul, pour toutes les zones ; ce compte a bien accès au dépôt |
| Pull requests revues par une autre personne que l'auteur | **aucune** : dix pull requests, zéro revue. La pull request n° 9, qui porte toute la remédiation, compte 29 commits et aucune revue demandée. Mise à jour du 16/10/2026 : 15 pull requests au moment de la fusion du 15/10/2026 (22 au 16/10, les suivantes ouvertes par Dependabot), toujours aucune revue ; le lot 1 est dans la n° 9, le lot 2 dans la n° 11, fusionnées dans `main` le 15/10/2026 (`664b20b`) sans approbation de revue, le commentaire de fusion précisant qu'elle « ne vaut pas approbation » |
| Protection locale | un hook git versionné refuse la poussée directe sur `main` ; il ne s'applique que s'il est activé sur chaque poste |

## Ce qui a été fait sans décision

| Action | Détail |
| --- | --- |
| `CODEOWNERS` réorganisé en huit zones | infrastructure, migrations, IA, paiements, authentification, privacy, stockage, sécurité ; le responsable est inchangé |
| Test de cohérence | `CodeOwnersContractTest` : les huit zones sont nommées, chaque chemin existe, chaque règle a un responsable |
| Règle de revue écrite | `CONTRIBUTING.md` |

Ajouter un second responsable revient à écrire son identifiant à la fin de
la ligne de la zone.

## Décision 1 : qui est responsable de quoi

Au moins deux personnes par zone. Une personne ne peut pas approuver sa
propre pull request : avec deux responsables, l'un revoit l'autre.

| Zone | Chemins principaux | Responsable 1 | Responsable 2 |
| --- | --- | --- | --- |
| Sécurité | `src/Presentation/Middlewares`, `AccessControls`, `src/Shared/Infrastructure/Security` | | |
| Paiements | `src/Billing`, `packages/avatawork/paystack` | | |
| Authentification | `src/User`, routes d'authentification | | |
| IA | `src/Ai` | | |
| Stockage | `src/File`, `src/Shared/Infrastructure/FileSystem`, `Uploads` | | |
| Privacy | `src/User/*/Privacy` | | |
| Infrastructure | `.github`, `docker`, `bootstrap`, `config`, `scripts` | | |
| Migrations | `migrations`, `src/Shared/Infrastructure/Database` | | |

Point d'attention : le responsable actuel est le compte de l'auteur
d'origine. Sa présence après la période de transition (US-140) est à
décider.

## Décision 2 : comment rendre la revue obligatoire

| Option | Ce qu'elle permet | Ce qu'elle demande |
| --- | --- | --- |
| A. Rester en l'état | règle écrite, respectée par discipline | rien ; aucune garantie technique |
| B. Passer le compte propriétaire à une offre payante | protection de branche : revue obligatoire, CI verte obligatoire, revue des responsables de zone | abonnement du compte personnel |
| C. Transférer le dépôt dans une organisation GitHub avec une offre d'équipe | tout B, plus les équipes demandées par la fiche et la gestion des membres | création de l'organisation, abonnement par utilisateur, transfert du dépôt |

L'option C est la seule qui satisfait la fiche US-150 à la lettre, puisque
celle-ci demande des équipes. Le coût de B et de C n'est pas chiffré ici :
aucun tarif n'a été relevé.

Réglages à appliquer sur `main` une fois B ou C en place :

| Réglage | Valeur |
| --- | --- |
| Pull request obligatoire avant fusion | oui |
| Approbations requises | au moins une, d'une autre personne que l'auteur |
| Revue des responsables de zone requise | oui |
| Approbation annulée par un nouveau commit | oui |
| Contrôles requis | les neuf jobs de la CI, non imposés tant que la protection de `main` n'existe pas (US-151) |
| Poussée directe et poussée forcée | interdites, administrateurs compris |

## Décision 3 : la pull request n° 9

Dépassé : le lot 1 (n° 9) et le lot 2 (n° 11) ont été fusionnés dans `main`
le 15/10/2026 sans approbation de revue. La revue reste à faire a
posteriori, sur la version fusionnée (branche `fusion/v51`). Texte d'origine :

Toute la remédiation est dans une seule pull request, sans revue. Avant de
la fusionner, une revue par une autre personne que son auteur est la
première application de la règle. Sa taille rend une revue d'ensemble
difficile : une lecture par épopée, à l'aide du dossier de preuves, est
possible.

## Validation

| | Nom | Date | Signature |
| --- | --- | --- | --- |
| Responsables désignés, tableau de la décision 1 rempli : | | | |
| Option retenue pour la décision 2 : | | | |
| Revue a posteriori des pull requests n° 9 et n° 11 confiée à : | | | |
