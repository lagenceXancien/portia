# US-143 — Plan de transfert de compétences

À compléter par le vendeur et l'acquéreur. Préparé le 2026-09-30 par le
développement.

La fiche demande un plan et des sessions **réalisées avec preuves**. Le
plan est proposé ci-dessous. **Aucune session n'a eu lieu** : le tableau
des preuves est vide et le restera tant que les sessions ne sont pas
tenues.

## Objectif

Au moins deux personnes capables, sans l'auteur d'origine, de déployer,
diagnostiquer, corriger et faire évoluer le produit.

| Personne à former | Rôle visé |
| --- | --- |
| à désigner | développement |
| à désigner | exploitation |

## Sessions proposées

Une session par thème de la fiche. Le support existe pour chacune ; la
session sert à ce que le document ne dit pas.

| N° | Thème | Support à lire avant | Ce que la session doit apporter | Exercice de validation |
| --- | --- | --- | --- | --- |
| 1 | Architecture | [ARCHITECTURE.md](../../developer/ARCHITECTURE.md), [MODULES.md](../../developer/MODULES.md) | raisons des choix, zones fragiles, dette connue | suivre une requête de chat de la route à la base |
| 2 | Sécurité | [SECURITY.md](../../developer/SECURITY.md), dossier de remédiation | historique des incidents, surfaces à risque | lire le journal d'audit et vérifier la chaîne |
| 3 | Déploiement et exploitation | [RUNBOOK.md](../../RUNBOOK.md), [DEPLOYMENT.md](../../infrastructure/DEPLOYMENT.md), [BACKUP.md](../../infrastructure/BACKUP.md) | production réelle, habitudes d'exploitation | déployer sur un environnement vierge, puis restaurer une sauvegarde |
| 4 | Dépendances d'IA | [EXTERNAL-SUPPLIERS.md](../../developer/EXTERNAL-SUPPLIERS.md), [SERVICE_CONTINUITY.md](../../infrastructure/SERVICE_CONTINUITY.md) | fournisseurs réellement utilisés, coûts, quotas, registre des modèles | ajouter un modèle au registre et l'affecter à un plan |
| 5 | Paiements | documentation du module Billing, dossier US-100 | flux réels, rapprochement, litiges, abonnements en cours | jouer un achat en mode test de bout en bout |
| 6 | Multi-tenant | ARCHITECTURE.md paragraphe 5.1, dossier US-105 | règles d'isolation, cas limites connus | démontrer qu'un membre d'un autre espace est refusé |

Ordre conseillé : 3, puis 1, 2, 6, 5, 4. L'exploitation d'abord : c'est ce
qui manque le premier jour.

## Preuves attendues par session

| Preuve | Forme |
| --- | --- |
| Date et durée | inscrites dans le tableau ci-dessous |
| Participants | noms du formateur et des personnes formées |
| Support | document utilisé, ou enregistrement |
| Compte rendu | questions posées, réponses, points restés ouverts |
| Exercice | réalisé par la personne formée, résultat constaté |
| Mise à jour de la documentation | ce qui a été appris est reporté dans le document concerné |

## Suivi

| N° | Date | Formateur | Participants | Compte rendu | Exercice validé |
| --- | --- | --- | --- | --- | --- |
| 1 | | | | | |
| 2 | | | | | |
| 3 | | | | | |
| 4 | | | | | |
| 5 | | | | | |
| 6 | | | | | |

## Dépendances

| Story | Lien |
| --- | --- |
| US-140 | la disponibilité du vendeur pour ces sessions doit être au contrat |
| US-141, US-142 | supports, livrés |
| US-144 | la revue de code croisée prolonge le transfert après les sessions |
