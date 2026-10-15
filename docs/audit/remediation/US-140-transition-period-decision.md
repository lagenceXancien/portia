# US-140 — Décision : période de transition avec le vendeur

Décision attendue de l'acquéreur et du vendeur. Préparé le 2026-09-30 par
le développement.

La fiche demande une période d'au moins six mois d'accompagnement, inscrite
au contrat. C'est un engagement contractuel : cette note ne le remplace
pas. Elle décrit la dépendance constatée et ce que la clause devrait
couvrir pour être utile à l'exploitation.

## Ce qui est constaté

| Constat | Détail |
| --- | --- |
| Historique d'origine | non repris : le dépôt `lagenceX/portia` commence par un commit d'import. L'audit attribuait 100 % du code à un seul auteur |
| Auteurs dans ce dépôt | 12 commits de l'import et de la mise en conteneur, 29 commits de remédiation, 7 de Dependabot |
| Personnes ayant un accès en écriture | quatre comptes, plus le compte propriétaire |
| Responsable de revue déclaré | un seul compte pour toutes les zones, `.github/CODEOWNERS` |
| Connaissance documentée | runbook, architecture, modules, sécurité, exploitation : rédigés pendant la remédiation à partir du code, sans l'auteur d'origine |

La documentation a été écrite en lisant le code. Elle ne contient pas ce
que seul l'auteur sait : les raisons des choix, les incidents passés, les
réglages réels de la production, les comptes chez les fournisseurs.

## Ce que la clause devrait couvrir

| Élément | À préciser au contrat |
| --- | --- |
| Durée | au moins six mois à compter de la cession ; date de début et de fin |
| Disponibilité | volume garanti, par exemple en jours par mois ; délai de réponse à une question ; délai d'intervention sur un incident bloquant |
| Périmètre | questions sur le code, aide au diagnostic d'incident, transfert des comptes des fournisseurs, sessions de formation (US-143), revue des changements sensibles |
| Hors périmètre | développement de nouvelles fonctions, sauf accord séparé |
| Livrables | sessions de formation tenues, comptes transférés, réponses écrites versées à la documentation |
| Personne engagée | nommée ; remplaçant en cas d'indisponibilité |
| Accès | durée et étendue de l'accès du vendeur au dépôt et à la production ; retrait à la fin |
| Confidentialité et propriété | les travaux de la transition appartiennent à l'acquéreur |
| Sortie | conditions de fin anticipée ; état des lieux final |

Aucune de ces valeurs n'est fixée ici.

## Questions à poser au vendeur dès le début de la transition

| Question | Pourquoi |
| --- | --- |
| Quels fournisseurs sont réellement utilisés en production, avec quels comptes ? | [US-133](US-133-supplier-contracts-request.md) |
| Où tourne la production actuelle, et comment est-elle déployée ? | la cible n'est pas définie dans le dépôt |
| Quelles sauvegardes de production existent aujourd'hui ? | les scripts livrés sont nouveaux |
| Quels incidents ont eu lieu, et comment ont-ils été résolus ? | absent de la documentation |
| Des bibliothèques ont-elles été modifiées dans une version livrée ? | [US-124](US-124-licence-confirmation-request.md) |
| Quels réglages de l'administration sont indispensables ? | ils sont en base, pas dans le code |

## Validation

| | Nom | Date | Signature |
| --- | --- | --- | --- |
| Durée et disponibilité retenues : | | | |
| Clause inscrite au contrat, référence : | | | |
