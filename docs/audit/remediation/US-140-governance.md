# US-140 à US-144 et US-150 — Gouvernance du code et transfert de compétences

Date : 2026-09-30.

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-140 | Période de transition de six mois | [note de décision](US-140-transition-period-decision.md) prête ; **engagement contractuel à conclure par l'acquéreur et le vendeur** |
| US-141 | Runbook opérationnel | fait : [RUNBOOK.md](../../RUNBOOK.md) |
| US-142 | Documentation des modules | faite : [MODULES.md](../../developer/MODULES.md) |
| US-143 | Plan de transfert et formations | [plan proposé](US-143-knowledge-transfer-plan.md) ; **aucune session tenue, aucune preuve** |
| US-144 | Revues de code systématiques | règle écrite ; **non appliquée et non imposable en l'état** |
| US-150 | Plusieurs responsables par zone | zones définies ; **un seul responsable, noms à fournir** : [note de décision](US-150-code-owners-decision.md) |

## US-141 — Runbook

| Critère de la fiche | Paragraphe du runbook |
| --- | --- |
| Installation locale | 1 |
| Build, tests | 2 |
| Déploiement | 3 |
| Configuration production | 4 |
| Sauvegarde et restauration | 5 |
| Diagnostic d'incident | 6 |
| Redémarrage des services | 7 |
| Rotation des secrets | 8 |
| Supervision | 9 |

Un test vérifie que ces neuf paragraphes existent et que tout lien relatif
de la documentation mène à un fichier : 64 documents, aucun lien cassé.

Les commandes de diagnostic du paragraphe 6 ont été exécutées sur la
recette le 30/09/2026. Deux d'entre elles ont été corrigées à cette
occasion : le journal d'erreurs du jour n'existe que s'il y a eu une
erreur.

Limites : la production cible n'est pas définie, donc le runbook décrit la
pile Docker de référence. Les titulaires des rôles d'exploitation sont à
désigner. L'inventaire des secrets réels dépend de US-003.

Constat fait en exécutant le runbook sur la recette : la vérification de
la chaîne d'audit y échoue. Cause probable : le trousseau d'audit de la
recette a été régénéré le 28/09 sous le même numéro de version, alors que
la première ligne du journal date du 25/09. C'est le cas que le paragraphe
8 du runbook interdit. La recette n'a pas été modifiée.

## US-142 — Modules

| Critère | Résultat |
| --- | --- |
| Rôle, flux principaux, dépendances, données, points de vigilance pour chacun des onze modules | MODULES.md, paragraphes 1 à 11 |
| ARCHITECTURE.md complété | renvoi vers MODULES.md ; état réel de Publication, Chatbot et Import inscrit dans la carte des modules |

Méthode : lecture du code module par module, puis contrôle des affirmations
les plus lourdes sur le code et, pour le blog, sur la recette.

Ce que cette lecture a révélé, détaillé dans MODULES.md, paragraphe 12 :

| Constat | Vérifié |
| --- | --- |
| Le renouvellement d'un abonnement remet les crédits sans lien avec le paiement ; les webhooks ignorent les échecs de paiement | code lu : `SubscriptionEntity::renew()`, gestionnaires de webhook |
| Les crédits d'un espace sont modifiés sans verrou ni version | code lu : aucune colonne de version sur `WorkspaceEntity` |
| Un écouteur en échec arrête les tâches planifiées suivantes | code lu : boucle sans capture d'exception |
| Les fichiers d'une présentation partagée ignorent le mot de passe ; déverrouillage sans limite d'essais | code lu |
| L'effacement purge toute table qui porte `workspace_id` | code lu |
| Le module Publication n'est pas activé : ses routes répondent 500 | recette : `GET /blog` et `/blog/rss.xml` renvoient 500 |
| Chatbot : données seules ; Import : aucun adaptateur | code lu |
| Migrations MySQL jouées dans l'ordre alphabétique | configuration par défaut de la bibliothèque |

Aucun de ces constats n'a été corrigé : ils dépassent la story, qui est
documentaire. Les conséquences marquées « probable » dans MODULES.md n'ont
pas été reproduites.

## US-144 et US-150 — Revue et responsables

| Fait constaté sur GitHub | Détail |
| --- | --- |
| Propriétaire du dépôt | compte personnel : pas d'équipes possibles |
| Protection de branche | refusée par GitHub pour ce dépôt privé avec l'offre actuelle |
| Pull requests revues par un tiers | 0 sur 10 |
| Comptes ayant accès en écriture | 4, plus le propriétaire |
| Responsable unique dans `CODEOWNERS` | oui ; son compte a bien accès au dépôt |

| Livré | Détail |
| --- | --- |
| `.github/CODEOWNERS` | réorganisé en huit zones ; responsable inchangé |
| `CodeOwnersContractTest` | 4 tests : zones nommées, chemins existants, un responsable par règle |
| `CONTRIBUTING.md` | règle de revue par une autre personne que l'auteur |
| Note de décision | responsables à désigner ; trois options pour rendre la revue obligatoire |

Le critère « chaque PR revue par une personne autre que l'auteur » n'est
pas rempli. Il ne peut pas l'être par le seul développement.

## Contrôles

| Contrôle | Résultat |
| --- | --- |
| Suite PHPUnit complète | 1 799 tests réussis |
| Gitleaks | aucun constat |

Aucun fichier de `src/` n'est modifié.
