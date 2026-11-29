# Couverture de code

Comment la couverture des tests PHP est mesurée, protégée contre la
régression et augmentée (US-100 à US-102). Mesures du 30/09/2026 ; les
preuves sont dans le
[dossier de remédiation](../audit/remediation/US-100-coverage.md).

## 1. Mesure

| Élément | Choix |
| --- | --- |
| Pilote | PCOV 1.0.12 |
| Périmètre | tous les fichiers de `src/`, testés ou non (`processUncoveredFiles`) |
| Indicateur suivi | lignes couvertes sur lignes exécutables |
| Rapports | Clover XML, HTML, résumé texte, dans `var/reports/coverage/` |
| Suite mesurée | suite unitaire ; les suites MySQL et S3 ne sont pas comptées |

Les rapports sont déclarés dans `phpunit.xml`. Sans pilote de couverture,
PHPUnit affiche un avertissement et exécute les tests normalement ;
`--no-coverage` le fait taire.

En local, avec PCOV installé :

```bash
composer code-coverage          # tests et rapports
npm run qa:coverage             # comparaison avec la référence
```

## 2. Non-régression

`scripts/coverage-gate.mjs` compare le rapport Clover à la référence
`scripts/coverage-baseline.json`. Le job CI « PHP code coverage » l'exécute
à chaque poussée.

| Situation | Résultat |
| --- | --- |
| Couverture égale ou supérieure à la référence | réussite |
| Baisse de plus de 0,05 point | échec du job |
| Hausse | réussite, avec rappel de relever la référence |

Relever la référence, dans le même changement que les tests ajoutés :

```bash
composer code-coverage && node scripts/coverage-gate.mjs --update
```

Du code ajouté sans test fait baisser le pourcentage : le job échoue. C'est
voulu. Abaisser la référence reste possible par `--update`, à justifier
dans la revue.

La tolérance de 0,05 point absorbe les écarts de décompte entre deux
versions correctives de PHP. Elle est inscrite dans la référence.

## 3. Point de départ

| | Lignes couvertes | Lignes | Couverture |
| --- | --- | --- | --- |
| Rapport initial, avant les tests d'EP-07 | 27034 | 68564 | 39,43 % |
| Référence actuelle | 27882 | 68000 | 41 % |

Zones prioritaires du plan de remédiation :

| Zone | Lignes | Initial | Actuel |
| --- | --- | --- | --- |
| Billing | 4159 | 32,77 % | 40,61 % |
| User | 3733 | 62,36 % | 65,31 % |
| Ai | 18366 | 39,87 % | 41,72 % |
| Workspace | 1047 | 58,17 % | 58,17 % |
| Privacy | 2006 | 79,01 % | 83,9 % |
| Migration | 617 | 68,4 % | 68,4 % |

`Privacy` et `Migration` ne sont pas des modules : ce sont les fichiers
dont le chemin contient ce mot, répartis dans plusieurs modules.

Tous les modules, du plus gros au plus petit :

| Module | Lignes | Initial | Actuel |
| --- | --- | --- | --- |
| Presentation | 20353 | 27,33 % | 28,54 % |
| Ai | 18366 | 39,87 % | 41,72 % |
| Progression | 5149 | 70,56 % | 70,56 % |
| Shared | 4350 | 44,83 % | 44,83 % |
| Billing | 4159 | 32,77 % | 40,61 % |
| User | 3733 | 62,36 % | 65,31 % |
| WorkFolder | 2151 | 73,83 % | 73,83 % |
| Preset | 1177 | 28,38 % | 28,38 % |
| Workspace | 1047 | 58,17 % | 58,17 % |
| ClientPresentation | 1017 | 64,6 % | 64,6 % |
| Option | 815 | 68,22 % | 68,22 % |
| Plugin | 727 | 35,9 % | 35,9 % |
| Publication | 705 | 2,13 % | 2,13 % |
| Chatbot | 647 | 2,01 % | 2,01 % |
| Voice | 610 | 6,89 % | 13,11 % |
| Dataset | 530 | 8,49 % | 8,49 % |
| Assistant | 490 | 22,65 % | 22,65 % |
| Cron | 438 | 22,15 % | 22,15 % |
| Affiliate | 398 | 8,54 % | 8,54 % |
| File | 377 | 53,85 % | 57,03 % |
| Stat | 302 | 7,28 % | 7,28 % |
| Import | 226 | 3,98 % | 3,98 % |
| Category | 132 | 3,79 % | 3,79 % |
| VisualStudio | 59 | 30,51 % | 30,51 % |
| (root) | 42 | 73,81 % | 76,19 % |

## 4. Plan d'augmentation

Objectif recommandé par le plan de remédiation : 50 % en douze mois.

**Statut C-050 (29/11/2026) : objectif de 50 % atteint (`50,72 %`, 64 101 / 126 376 lignes).**
La référence `scripts/coverage-baseline.json` est relevée à `50,72 %` (non-régression
bloquante dans le job CI `php-coverage`).

**Historique et suite proposée (à valider par l'acquéreur) :**

| Échéance | Couverture des lignes | Statut / cible |
| --- | --- | --- |
| 30/09/2026, départ | 41 % | atteint (EP-07) |
| 19/10/2026 (`f59bec8`) | 49,66 % | atteint (fusion V5.1) |
| 29/11/2026 (C-050) | **50,72 %** | **atteint — objectif 50 % franchi et verrouillé en CI** |
| 31/03/2027 (post-clôture) | 52,5 % | proposé (priorité `Billing` > 55 % et `Presentation`) |
| 30/09/2027 (post-clôture) | 55 % | proposé |

Ordre de priorité, celui du plan : Billing, User, Ai, Workspace, Privacy,
Migration.

| Priorité | Zone | Où porter l'effort |
| --- | --- | --- |
| 1 | Billing | création des paiements et abonnements Stripe, conversion de devises, commandes et coupons |
| 2 | User | inscription, changement de mot de passe, vérification d'adresse |
| 3 | Ai | le plus gros module : services des fournisseurs avec API simulées (US-107) |
| 4 | Workspace | invitations, membres, allocations de crédits |
| 5 | Privacy | déjà la zone la mieux couverte ; export et effacement (US-108, US-109) |
| 6 | Migration | migrations de données restantes |

Le module `Presentation` pèse près d'un tiers des lignes et n'est couvert
qu'à un quart. Il ne figure pas dans les priorités du plan, mais l'objectif
de 50 % ne peut pas être atteint sans lui : les tests d'autorisation
(US-105) et de stockage (US-106) y contribueront.

Un pourcentage ne dit pas ce qui est vérifié. Les tests ajoutés doivent
porter sur des comportements à risque, pas sur des accesseurs.

## 5. Décisions attendues

| Décision | Décideur |
| --- | --- |
| Valider ou modifier les paliers trimestriels | acquéreur |
| Rendre les paliers bloquants en CI à leur échéance, ou les suivre seulement | acquéreur et développement |
