# US-151 et US-152 — Protection de la branche `main` et politique de revue

Date : 2026-09-30.

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-151 | Pull requests avec revue obligatoires sur `main` | **non appliqué** : GitHub le refuse avec l'offre actuelle ; règles prêtes à appliquer par l'administrateur |
| US-152 | Politique de revue et rôles de validation | rédigée dans `CONTRIBUTING.md` ; **personnes à désigner par l'acquéreur** |

## US-151 — Ce qui empêche la protection

Constat du 30/09/2026, par l'API de GitHub :

| Point | Constat |
| --- | --- |
| Protection de branche sur `main` | absente |
| Réponse de GitHub à la lecture des règles | « Upgrade to GitHub Pro or make this repository public to enable this feature » |
| Cause | dépôt privé détenu par un compte personnel, offre gratuite |
| Seule protection en place | un hook git local qui refuse la poussée sur `main`, à activer sur chaque poste et contournable par une variable |

Le responsable de la fiche est l'administrateur GitHub de l'acquéreur. Le
développement ne peut ni changer l'offre, ni appliquer les règles.

## Ce qui est prêt

| Élément | Rôle |
| --- | --- |
| `.github/rulesets/main-protection.json` | les règles, au format attendu par GitHub |
| `scripts/check-branch-protection.sh` | lecture seule : dit, règle par règle, si `main` est protégée |
| `BranchProtectionContractTest` | échoue si un job de la CI est ajouté ou renommé sans mise à jour des règles |

Contenu des règles, critère par critère :

| Critère de la fiche | Règle préparée |
| --- | --- |
| PR obligatoire | fusion par pull request seulement ; une approbation au moins, d'une autre personne que l'auteur du dernier commit ; conversations résolues |
| Approbation des code owners | requise |
| CI verte requise | les neuf jobs (les neuf contextes de `main-protection.json`), branche à jour avec `main` ; non imposés tant que la protection de `main` n'existe pas (US-151) |
| Force-push interdit | interdit, ainsi que la suppression de la branche |
| Approbation périmée | annulée par tout nouveau commit |
| Contournement | aucun, administrateurs compris |

L'exception de la fiche, la purge d'historique US-002, est faite. Une
nouvelle réécriture d'historique demanderait de suspendre la règle, de
façon planifiée et tracée.

## Procédure pour l'administrateur GitHub

Dans cet ordre.

| Étape | Action |
| --- | --- |
| 1 | Décider de l'offre : compte payant, ou organisation avec une offre d'équipe. Voir [US-150-code-owners-decision.md](US-150-code-owners-decision.md), décision 2 |
| 2 | Désigner au moins deux responsables par zone dans `.github/CODEOWNERS` |
| 3 | Appliquer les règles |
| 4 | Vérifier |

**L'étape 2 doit précéder l'étape 3.** Avec un seul responsable par zone,
exiger l'approbation des code owners bloquerait toute pull request écrite
par ce responsable : il ne peut pas approuver la sienne.

Appliquer, avec un compte administrateur du dépôt :

```bash
gh api --method POST repos/lagenceX/portia/rulesets --input .github/rulesets/main-protection.json
```

Vérifier :

```bash
scripts/check-branch-protection.sh
```

Résultat du contrôle aujourd'hui :

```text
MISSING  pull request required before merging
MISSING  approval of the code owners required
MISSING  green CI required
MISSING  force push forbidden
MISSING  branch deletion forbidden
The branch main of lagenceX/portia is not protected as required.
```

Le contrôle final consiste à tenter une poussée directe sur `main` et une
fusion sans approbation : les deux doivent être refusées.

Si le dépôt est transféré dans une organisation, remplacer `lagenceX/portia`
par le nouveau nom dans les deux commandes.

## US-152 — Politique de revue

| Critère de la fiche | Emplacement dans `CONTRIBUTING.md` |
| --- | --- |
| Rôles | « Politique de revue », tableau des rôles : auteur, relecteur, responsable de zone, responsable sécurité, manager, administrateur GitHub |
| Nombre d'approbations par zone | tableau : une approbation pour tout changement, celle d'un responsable pour sa zone, deux pour un risque critique |
| Qui approuve une exception CVE | le manager ou un responsable sécurité, jamais l'auteur de l'exception |

D'où viennent les nombres : une approbation par une autre personne que
l'auteur vient de la fiche US-144 ; l'approbation des responsables de zone,
de la fiche US-151 ; la seconde revue pour un risque critique figurait déjà
dans le modèle de pull request du dépôt. La règle sur les exceptions CVE
existait déjà ; elle est reprise sans changement.

Ce qui reste à l'acquéreur :

| Point | État |
| --- | --- |
| Nom du manager | à désigner |
| Noms des responsables de zone | à désigner, US-150 |
| Validation des nombres d'approbations | à confirmer |

Tant que les personnes ne sont pas désignées et que la branche n'est pas
protégée, la politique est écrite mais non appliquée : aucune des 15 pull
requests du dépôt à la date de la fusion du 15/10/2026 n'a été revue ; le
lot 2, pull request n° 11, a été fusionné ce jour-là sans approbation de revue.

## Contrôles

| Contrôle | Résultat |
| --- | --- |
| `BranchProtectionContractTest` | 3 tests réussis |
| ShellCheck sur le script de contrôle | aucune remarque |
| Suite PHPUnit complète | 1 802 tests réussis |
