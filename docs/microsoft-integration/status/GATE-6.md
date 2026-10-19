# Gate 6 — État d’implémentation

Décision : **HOLD généralisation**. Confiance architecture : élevée sur les invariants locaux, faible sur l’exploitabilité externe non mesurée. Couverture : preuves automatisables locales disponibles ; preuves pilote/opérations absentes.

## Livré localement sans dépendre du pilote

- G6-B01/B02/B04/B05/B07/B08/B09 : machine d’onboarding et commandes communes assisté/self-service, validation tenant, reprise, santé bornée et runbook.
- G6-C02/C03 : revue d’accès pseudonymisée, identités actives, session/authorization versions et révocation d’urgence.
- G6-D03/D04/D07/D08 : quotas workspace/tenant, ordonnancement équitable, pagination/cache partitionnés, `Retry-After`, jitter, circuit breaker et migrations jumelles.
- G6-E01/E05/E06/E08/E09 : threat model, minimisation, permissions exactes, retrait local complet, privacy export et dossier documentaire.
- G6-F03/F05/F07/F08 : runbooks d’incident, capacités indépendantes par connexion, diagnostic et détection de dérive.
- G6-G02/G03/G05/G06/G08 : entitlements, prérequis, règle d’exception, retrait et guide administrateur.
- G6-H02/H04 : frontières d’autorisation et idempotence couvertes localement sur les composants critiques.

## Différé par décision explicite

- G6-C04/C06 SCIM : non déclenché. G6-C05 est cadré dans `SCIM-DECISION.md`; implémentation interdite sans exigence écrite du premier client.
- G6-G04 : aucun déploiement/cohorte/rollback externe sans autorisation explicite.

## HOLD externes bloquant la Gate

- G6-A01 à A06 : pilote inexistant, donc aucun rapport, incident, friction ou revue de sortie.
- G6-C01/C03/C07 : échelle réelle, overage groupes, invités/B2B et révocations multi-tenant.
- G6-D01/D02/D05/D06 : SLO, charge, RTO/RPO, restauration et panne des dépendances en environnement représentatif.
- G6-E02/E03/E04/E07 : revue indépendante, DPIA/rétention et exercice cryptographique signé.
- G6-F01/F02/F04/F06 : tableaux de bord, alertes/astreinte, support temporaire et communication contractuelle.
- G6-G01/G04/G07 : responsables, cohortes et catalogue réel de compatibilité tenant.
- G6-H01/H03/H05/H06 : E2E sur plusieurs tenants, cycles longs, conformité et dossier de décision signé.

## Risques résiduels

- Aucun seuil de disponibilité, capacité, coût, RTO/RPO ou rétention n’est approuvé.
- L’extracteur documentaire existant reçoit le contenu complet après un téléchargement streaming borné à 25 MiB ; mesurer le pic mémoire avant pilote.
- Les métriques structurées et alertes ne peuvent être finalisées sans backend d’observabilité et seuils approuvés.
- MySQL n’a pas été exercé localement sur un serveur réel.

## Preuves locales

- Suite Microsoft consolidée : 88 tests, 310 assertions, succès.
- Régression PHP complète : 2 040 tests, 45 410 assertions, 2 ignorés, succès. L’attente obsolète du test Studio a été alignée sur la navigation à plat déjà versionnée, sans modification du rendu produit.
- Catalogue français strict : 17 tests, 8 526 assertions, succès.
- Suite JavaScript : 43 fichiers et 368 tests, succès ; build Vite, succès avec avertissements CSS/taille de bundle préexistants.
- Migration SQLite fraîche jusqu’à `Version45300`, succès ; migrations jumelles MySQL présentes, exécution MySQL réelle en HOLD.
- PHPStan et PHPCS ciblés sur Microsoft et ses handlers : succès ; OpenAPI synchronisé et valide.

## Décision de sortie

**HOLD — aucune généralisation.** Prochaine décision humaine : nommer Sécurité/Produit/Architecture/DPO, approuver rétention et SLO, puis autoriser un environnement Microsoft de validation. Aucun GO ne peut être prononcé sur preuves simulées.
