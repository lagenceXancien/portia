# Mise en œuvre de la cartographie du 13 septembre 2026

Ce relevé est l’historique intermédiaire du lot 1. La clôture locale finale et ses preuves figurent dans [closure-status.md](archive/closure-status.md). La production reste désactivée. Aucun appel fournisseur payant ni courriel réel n'est utilisé dans ce relevé.

## Finance et reprises

- Le banc Billing passe de huit à douze contrôles de solde persisté. Une mission est poursuivie sous trois mandats successifs : dépenses respectives de 10, 8 et 6 crédits, cumul de 24, plafond constant de 30. Le rejeu de l'admission et du règlement ne modifie pas ces attributions.
- Un quatrième consentement ne suffit pas lorsque le portefeuille est insuffisant. Le refus de réservation annule l'engagement du nouveau mandat dans la même transaction ; les anciennes dépenses restent inchangées.
- Deux processus concurrents règlent la même réservation avec des montants différents, puis un règlement affronte une libération. Le contrôle relit le débit, le statut et le solde réservé en base et vérifie le rejeu. Les deux ordres admissibles sont acceptés ; aucun double débit n'est accepté.
- Le banc authentifié peut désormais utiliser une base MySQL locale jetable vide, via `node scripts/qa-agents-mysql.mjs --authenticated`. SQLite conserve son mode existant. Les services et identités de production ne sont pas modifiés.
- Le scénario authentifié est étendu à une lecture documentaire, une notification vers le transport nul, puis une reprise dans la même mission. Les sessions, tours et éléments simulés ont des identifiants distincts entre tentatives.

## Anomalie reproduite et corrigée

Un outil exécuté au dernier passage du worker n'était pas inclus dans le total calculé avant son exécution. Le banc attendait 0,004 crédit et constatait 0,003. `MissionRunner` relit désormais les coûts d'opérations persistés avant le règlement. Un coût absent ou invalide reste inconnu et empêche le règlement ; le rapprochement permet ensuite de le terminer. Les tests ciblés couvrent ces deux situations et le rejeu.

La reprise MySQL échouait aussi avec `Data too long for column correlation_id` : les identifiants de continuation dépassaient les 64 caractères de Billing. La migration additive 46630 augmente cette capacité à 191 caractères et préserve les valeurs et l'index unique. SQLite conserve ses valeurs existantes, sa longueur VARCHAR n'étant pas contraignante. Le banc vérifie une clé utilisateur de 128 caractères, son rejeu, ainsi qu'un règlement créé avant migration. Le rapport `var/reports/agents-api-mysql-correlation-reproduction.txt` conserve la cause de la panne initiale.

Contrôles réalisés : 97 tests AgentWork / 358 assertions ; analyse statique niveau 5 du runner et des migrations ; suite PHP complète 2 788 tests / 44 167 assertions / 2 ignorés avant les derniers compléments de migration et de test ciblé. Les parcours authentifiés SQLite et MySQL (chacun 2 publics + 10 authentifiés) réussissent avec outil et reprise. La migration MySQL sur données anciennes, son rejeu, les 12 contrôles Billing et les courses financières réussissent également. Ces campagnes intermédiaires ne constituent pas la campagne de clôture sur l'état final de tous les lots.

La reprise MySQL échouait aussi avec `Data too long for column correlation_id` : les identifiants de continuation dépassaient les 64 caractères de Billing. La migration additive 46630 augmente cette capacité à 191 caractères et préserve les valeurs et l'index unique. SQLite conserve ses valeurs existantes, sa longueur VARCHAR n'étant pas contraignante. Le banc vérifie une clé utilisateur de 128 caractères, son rejeu, ainsi qu'un règlement créé avant migration. Le rapport `var/reports/agents-api-mysql-correlation-reproduction.txt` conserve la cause de la panne initiale.

Contrôles réalisés : 97 tests AgentWork / 358 assertions ; analyse statique niveau 5 du runner et des migrations ; suite PHP complète 2 788 tests / 44 167 assertions / 2 ignorés avant les derniers compléments de migration et de test ciblé. Le parcours authentifié SQLite (2 publics + 10 authentifiés) réussit avec outil et reprise. La migration MySQL sur données anciennes, son rejeu, les 12 contrôles Billing et les courses financières réussissent également. Ces campagnes intermédiaires ne constituent pas la campagne de clôture sur l'état final de tous les lots.

## Limites et contrôles restants

Les courses combinant toutes les commandes de lancement, extension, annulation et renouvellement ne sont pas toutes couvertes. Le parcours de correction après effacement réel de l'initiateur doit encore être distingué du test de correction sur archive. La reprise authentifiée avec outil est validée sur les deux bases ; ce résultat ne couvre pas encore toutes les variantes F1–F3.

Les rapports authentifiés sont séparés par base dans `var/reports/agents-api-authenticated-{sqlite,mysql}-tests.txt`. Les résumés d'exception du banc ont un fichier `-errors.txt` correspondant. Ils doivent être relus avec leur code de sortie ; les simulations ne constituent aucune qualification fournisseur.

Ces repères étaient ouverts au moment de ce relevé. Ils ont depuis été implémentés et vérifiés localement ; voir [closure-status.md](archive/closure-status.md) et [requirements-traceability.md](requirements-traceability.md).
